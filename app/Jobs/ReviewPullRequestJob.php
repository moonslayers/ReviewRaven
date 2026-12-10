<?php

namespace App\Jobs;

use App\Models\AgentSetting;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\AI\AiReviewService;
use App\Services\GitHub\GitHubFileService;
use App\Services\ReviewPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

class ReviewPullRequestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(public int $pullRequestId) {}

    public function handle(AiReviewService $ai, ReviewPublisher $publisher): void
    {
        $pullRequest = PullRequest::with(['repository.githubConnection', 'repository.aiProvider'])->findOrFail($this->pullRequestId);
        $repository = $pullRequest->repository;
        $connection = $repository->githubConnection;

        if ($pullRequest->last_reviewed_sha === $pullRequest->head_sha && $pullRequest->review_status === 'reviewed') {
            return;
        }

        $token = $connection->token;
        $github = new GitHubFileService($token);
        $user = $connection->user;
        $settings = AgentSetting::firstOrNew(['user_id' => $user->id], [
            'instructions' => 'Review carefully.',
            'min_severity' => 'info',
            'max_inline_comments' => 10,
            'ignored_paths' => [],
            'review_event' => 'COMMENT',
            'language' => 'en',
        ]);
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
                'status' => 'running',
                'started_at' => now(),
            ]);

            try {
                $result = $ai->review($pullRequest, $settings, $provider, $github);

                $severityRank = ['info' => 1, 'warning' => 2, 'error' => 3];
                $minRank = $severityRank[$settings->min_severity] ?? 1;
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

                $review = $publisher->publish(
                    $pullRequest,
                    $token,
                    $result['summary'],
                    $findings,
                    $settings->review_event ?: 'COMMENT',
                    (int) ($settings->max_inline_comments ?? 10)
                );

                $cost = ((($result['tokens_in'] / 1000) * (float) config('reviewraven.costs.input_per_1k', 0.002))
                    + (($result['tokens_out'] / 1000) * (float) config('reviewraven.costs.output_per_1k', 0.008)));

                $run->update([
                    'status' => 'completed',
                    'tokens_in' => $result['tokens_in'],
                    'tokens_out' => $result['tokens_out'],
                    'cost_estimate' => $cost,
                    'github_review_id' => $review['id'] ?? null,
                    'finished_at' => now(),
                ]);

                $pullRequest->update([
                    'last_reviewed_sha' => $pullRequest->head_sha,
                    'review_status' => 'reviewed',
                ]);

                return;
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                $run->update([
                    'status' => 'failed',
                    'error' => $lastError,
                    'finished_at' => now(),
                ]);
            }
        }

        $pullRequest->update(['review_status' => 'failed']);
        throw new \RuntimeException($lastError ?: 'All AI providers failed');
    }

    public function failed(Throwable $exception): void
    {
        $pullRequest = PullRequest::find($this->pullRequestId);
        $pullRequest?->update(['review_status' => 'failed']);
        ReviewRun::where('pull_request_id', $this->pullRequestId)
            ->where('status', 'running')
            ->update(['status' => 'failed', 'error' => $exception->getMessage(), 'finished_at' => now()]);
    }
}
