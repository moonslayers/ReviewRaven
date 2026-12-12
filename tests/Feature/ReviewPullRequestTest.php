<?php

use App\Jobs\ReviewPullRequestJob;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\AI\AiReviewService;
use App\Services\ReviewPublisher;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

it('is idempotent for same sha', function () {
    $pr = PullRequest::factory()->create([
        'head_sha' => 'sha1',
        'last_reviewed_sha' => 'sha1',
        'review_status' => 'reviewed',
    ]);

    (new ReviewPullRequestJob($pr->id))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class)
    );

    expect(ReviewRun::count())->toBe(0);
});

it('forces review even when sha is unchanged', function () {
    $pr = PullRequest::factory()->create([
        'head_sha' => 'sha1',
        'last_reviewed_sha' => 'sha1',
        'review_status' => 'reviewed',
    ]);

    expect(fn () => (new ReviewPullRequestJob($pr->id, true))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class)
    ))->toThrow(RuntimeException::class);
});

it('does not discard a forced update after a recent automatic dispatch', function () {
    Queue::fake();
    $pr = PullRequest::factory()->create();

    ReviewPullRequestJob::dispatch($pr->id);
    ReviewPullRequestJob::dispatch($pr->id, true);

    Queue::assertPushed(ReviewPullRequestJob::class, 2);
    Queue::assertPushed(ReviewPullRequestJob::class, fn (ReviewPullRequestJob $job): bool => $job->force === true);
});

it('still dedupes repeated automatic dispatches', function () {
    Queue::fake();
    $pr = PullRequest::factory()->create();

    ReviewPullRequestJob::dispatch($pr->id);
    ReviewPullRequestJob::dispatch($pr->id);

    Queue::assertPushed(ReviewPullRequestJob::class, 1);
});

it('uses a different unique id when forced', function () {
    $pr = PullRequest::factory()->create();

    expect((new ReviewPullRequestJob($pr->id))->uniqueId())
        ->toBe((string) $pr->id)
        ->not->toBe((new ReviewPullRequestJob($pr->id, true))->uniqueId());
});
