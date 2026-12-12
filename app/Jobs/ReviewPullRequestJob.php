<?php

namespace App\Jobs;

use App\Enums\PullRequestReviewStatus;
use App\Enums\ReviewRunStatus;
use App\Models\AgentSetting;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\AI\AiReviewService;
use App\Services\AI\ReviewRavenPrompt;
use App\Services\GitHub\GitHubFileService;
use App\Services\ReviewPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ReviewPullRequestJob implements ShouldBeUnique, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout;

    public int $tries;

    public int $uniqueFor;

    public function __construct(public int $pullRequestId, public bool $force = false)
    {
        $this->timeout = (int) config('reviewraven.job_timeout', 600);
        $this->tries = (int) config('reviewraven.job_tries', 1);
        $this->uniqueFor = (int) config('reviewraven.job_unique_for', 600);
    }

    /**
     * A forced run (/update) must not be swallowed by a recent automatic
     * dispatch for the same PR, so the flag is part of the unique key. Real
     * concurrency is still serialized by the cache lock and claimRun().
     */
    public function uniqueId(): string
    {
        return $this->force ? $this->pullRequestId.':force' : (string) $this->pullRequestId;
    }

    public function handle(AiReviewService $ai, ReviewPublisher $publisher): void
    {
        $pullRequest = PullRequest::with(['repository.githubConnection', 'repository.aiProvider'])->findOrFail($this->pullRequestId);
        $repository = $pullRequest->repository;

        if (! $repository || ! $repository->is_active) {
            return;
        }
        $connection = $repository->githubConnection;
        if ($repository->paused_until && $repository->paused_until->isFuture()) {
            return;
        }

        if (! $this->force && $pullRequest->last_reviewed_sha === $pullRequest->head_sha && $pullRequest->review_status === PullRequestReviewStatus::Reviewed) {
            return;
        }

        $lock = Cache::lock('review:pull-request:'.$pullRequest->id, $this->timeout + 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $pullRequest = $this->claimRun($pullRequest);
            if (! $pullRequest instanceof PullRequest) {
                return;
            }

            $isUpdate = filled($pullRequest->github_review_id);

            $token = $connection->token;
            $github = new GitHubFileService($token);
            $user = $connection->user;
            $settings = AgentSetting::firstOrNew(['user_id' => $user->id], ReviewRavenPrompt::agentDefaults());
            if (! $settings->exists) {
                $settings->save();
            }

            $providers = $ai->providersFor($pullRequest);
            $lastError = null;

            foreach ($providers as $provider) {
                $run = ReviewRun::create([
                    'pull_request_id' => $pullRequest->id,
                    'ai_provider_id' => $provider->id,
                    'model' => $provider->model,
                    'status' => ReviewRunStatus::Running,
                    'head_sha' => $pullRequest->head_sha,
                    'started_at' => now(),
                ]);

                try {
                    $result = $ai->review($pullRequest, $settings, $provider, $github);

                    $severityRank = ['info' => 1, 'warning' => 2, 'error' => 3];
                    $minRank = $severityRank[$settings->min_severity->value];
                    $ignored = $settings->ignored_paths ?? [];

                    $findings = array_values(array_filter($result['findings'], function (array $finding) use ($minRank, $ignored, $severityRank) {
                        $severity = $finding['severity'] ?? 'info';
                        if (($severityRank[$severity] ?? 1) < $minRank) {
                            return false;
                        }
                        foreach ($ignored as $pattern) {
                            if (Str::is($pattern, $finding['path'] ?? '')) {
                                return false;
                            }
                        }

                        return true;
                    }));

                    $event = $settings->review_event->value;
                    $maxInline = (int) ($settings->max_inline_comments ?? 10);

                    $guide = $result['review'];

                    if ($isUpdate) {
                        $review = $publisher->publishUpdate(
                            $pullRequest,
                            $token,
                            $result['summary'],
                            $findings,
                            $event,
                            $maxInline,
                            $run,
                            null,
                            $guide
                        );
                    } else {
                        $review = $publisher->publishInitial(
                            $pullRequest,
                            $token,
                            $result['summary'],
                            $findings,
                            $event,
                            $maxInline,
                            $run,
                            null,
                            $guide
                        );
                    }

                    $cost = ((($result['tokens_in'] / 1000) * (float) config('reviewraven.costs.input_per_1k', 0.002))
                        + (($result['tokens_out'] / 1000) * (float) config('reviewraven.costs.output_per_1k', 0.008)));

                    $run->update([
                        'status' => ReviewRunStatus::Completed,
                        'tokens_in' => $result['tokens_in'],
                        'tokens_out' => $result['tokens_out'],
                        'cost_estimate' => $cost,
                        'github_review_id' => $review['id'] ?? $run->github_review_id,
                        'finished_at' => now(),
                    ]);

                    $pullRequest->update([
                        'last_reviewed_sha' => $pullRequest->head_sha,
                        'review_status' => PullRequestReviewStatus::Reviewed,
                        'github_review_id' => $pullRequest->github_review_id ?: ($review['id'] ?? null),
                    ]);

                    return;
                } catch (Throwable $e) {
                    $lastError = $e->getMessage();
                    $run->update([
                        'status' => ReviewRunStatus::Failed,
                        'error' => $lastError,
                        'finished_at' => now(),
                    ]);

                    if ($publisher->published) {
                        throw $e;
                    }

                    if ($ai->isContextOverflow($e)) {
                        Log::error('Review exhausted context after compaction/chunking', [
                            'pull_request_id' => $pullRequest->id,
                            'provider_id' => $provider->id,
                            'error' => $lastError,
                        ]);
                        throw new \RuntimeException('CONTEXT_OVERFLOW_EXHAUSTED: '.$lastError, 0, $e);
                    }
                }
            }

            $pullRequest->update(['review_status' => PullRequestReviewStatus::Failed]);
            throw new \RuntimeException($lastError ?: 'All AI providers failed');
        } finally {
            $lock->release();
        }
    }

    /**
     * Atomically claim the pull request: reclaim stale runs, reject a fresh
     * concurrent one and mark the request running.
     */
    private function claimRun(PullRequest $pullRequest): ?PullRequest
    {
        return DB::transaction(function () use ($pullRequest): ?PullRequest {
            $fresh = PullRequest::query()->whereKey($pullRequest->getKey())->lockForUpdate()->firstOrFail();

            $fresh->reviewRuns()
                ->where('status', ReviewRunStatus::Running)
                ->where('started_at', '<', now()->subSeconds($this->timeout + 60))
                ->update(['status' => ReviewRunStatus::Failed, 'error' => 'Stale run reclaimed', 'finished_at' => now()]);

            if ($fresh->reviewRuns()->where('status', ReviewRunStatus::Running)->exists()) {
                return null;
            }

            $fresh->update(['review_status' => PullRequestReviewStatus::Running]);

            return $fresh;
        });
    }

    public function failed(Throwable $exception): void
    {
        $pullRequest = PullRequest::find($this->pullRequestId);
        $pullRequest?->update(['review_status' => PullRequestReviewStatus::Failed]);
        ReviewRun::where('pull_request_id', $this->pullRequestId)
            ->where('status', ReviewRunStatus::Running)
            ->update(['status' => ReviewRunStatus::Failed, 'error' => $exception->getMessage(), 'finished_at' => now()]);
    }
}
