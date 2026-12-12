<?php

namespace App\Jobs;

use App\Enums\PullRequestState;
use App\Models\AgentSetting;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Services\GitHub\GitHubClient;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class PollRepositoryJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public function __construct(public int $repositoryId)
    {
        $this->tries = (int) config('reviewraven.poll_job_tries', 3);
        $this->timeout = (int) config('reviewraven.poll_job_timeout', 60);
    }

    public function uniqueId(): string
    {
        return (string) $this->repositoryId;
    }

    public function handle(): void
    {
        $repository = Repository::with('githubConnection')->find($this->repositoryId);
        if (! $repository || ! $repository->is_active) {
            return;
        }
        if ($repository->paused_until && $repository->paused_until->isFuture()) {
            return;
        }

        $lock = Cache::lock('poll:repository:'.$repository->id, 120);
        if (! $lock->get()) {
            return;
        }

        try {
            $connection = $repository->githubConnection;
            $token = $connection?->token;
            [$owner, $repo] = explode('/', $repository->full_name, 2);

            $client = new GitHubClient($token);
            $pullsUrl = $client->url("/repos/{$owner}/{$repo}/pulls");
            $pullsQuery = [
                'state' => PullRequestState::Open,
                'sort' => 'updated',
                'direction' => 'desc',
                'per_page' => 100,
            ];

            $request = $client->request();

            if ($repository->pulls_etag) {
                $request = $request->withHeaders(['If-None-Match' => $repository->pulls_etag]);
            }

            $response = $request->get($pullsUrl, $pullsQuery);

            if ($response->status() === 304) {
                $repository->update(['last_polled_at' => now(), 'last_error' => null]);

                return;
            }

            if (in_array($response->status(), [403, 429], true)) {
                $retryAfter = $response->header('Retry-After');
                $reset = $response->header('X-RateLimit-Reset');
                $pausedUntil = null;
                if ($retryAfter) {
                    $pausedUntil = now()->addSeconds((int) $retryAfter);
                } elseif ($reset) {
                    $pausedUntil = Carbon::createFromTimestamp((int) $reset);
                } else {
                    $pausedUntil = now()->addMinutes((int) config('reviewraven.rate_limit_pause_minutes', 10));
                }
                $repository->update([
                    'paused_until' => $pausedUntil,
                    'last_error' => 'Rate limited: HTTP '.$response->status(),
                    'last_polled_at' => now(),
                ]);

                return;
            }

            if (! $response->successful()) {
                $repository->update(['last_error' => 'HTTP '.$response->status(), 'last_polled_at' => now()]);

                return;
            }

            $remaining = $response->header('X-RateLimit-Remaining');
            if ((int) $remaining < 500) {
                $reset = $response->header('X-RateLimit-Reset');
                $pausedUntil = $reset ? Carbon::createFromTimestamp((int) $reset) : now()->addMinutes((int) config('reviewraven.rate_limit_pause_minutes', 10));
                $repository->update(['paused_until' => $pausedUntil, 'last_error' => 'Rate limit low']);
            }

            $etag = $response->header('ETag');
            $repository->update([
                'pulls_etag' => $etag ?: $repository->pulls_etag,
                'last_polled_at' => now(),
                'last_error' => null,
            ]);

            $pulls = is_array($response->json()) ? $response->json() : [];
            $maxPages = max(1, (int) config('reviewraven.poll_max_pages', 3));
            $page = 1;
            $lastPageCount = count($pulls);

            // ETags are per page, so only the first page is conditional. Sort by
            // updated desc means any change bubbles to page 1, keeping the 304
            // check valid while the bounded pages cover older open PRs.
            while ($page < $maxPages && $lastPageCount === 100) {
                $page++;
                $pageResponse = $client->request()->get($pullsUrl, $pullsQuery + ['page' => $page]);

                if (! $pageResponse->successful()) {
                    break;
                }

                $batch = $pageResponse->json();
                if (! is_array($batch) || $batch === []) {
                    break;
                }

                array_push($pulls, ...$batch);
                $lastPageCount = count($batch);
            }

            $rows = [];
            foreach ($pulls as $pr) {
                $rows[] = [
                    'repository_id' => $repository->id,
                    'number' => $pr['number'],
                    'head_sha' => $pr['head']['sha'] ?? null,
                    'state' => $pr['state'] ?? PullRequestState::Open,
                    'is_draft' => (bool) ($pr['draft'] ?? false),
                    'last_seen_at' => now(),
                    'updated_at' => now(),
                    'created_at' => now(),
                ];
            }

            if ($rows !== []) {
                PullRequest::upsert(
                    $rows,
                    ['repository_id', 'number'],
                    ['head_sha', 'state', 'is_draft', 'last_seen_at', 'updated_at']
                );
            }

            $settings = $connection?->user ? AgentSetting::where('user_id', $connection->user->id)->first() : null;

            foreach ($pulls as $pr) {
                $number = $pr['number'];
                $headSha = $pr['head']['sha'] ?? null;
                $isDraft = (bool) ($pr['draft'] ?? false);

                $pullRequest = PullRequest::where('repository_id', $repository->id)
                    ->where('number', $number)
                    ->first();

                // Deduplication lives in ReviewPullRequestJob (ShouldBeUnique +
                // atomic claim), so dispatching here can never double-run it.
                if (! $isDraft && $headSha && $pullRequest && $pullRequest->last_reviewed_sha !== $headSha && class_exists(ReviewPullRequestJob::class)) {
                    if ($repository->shouldAutoReviewOnUpdate($settings)) {
                        ReviewPullRequestJob::dispatch($pullRequest->id)->onQueue('reviews');
                    }
                }
            }
        } catch (\Throwable $e) {
            $repository->update(['last_error' => $e->getMessage(), 'last_polled_at' => now()]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $e): void
    {
        Repository::where('id', $this->repositoryId)->update(['last_error' => $e->getMessage()]);
    }
}
