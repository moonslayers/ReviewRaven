<?php

use App\Jobs\ReviewPullRequestJob;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use App\Services\AI\AiReviewService;
use App\Services\ReviewPublisher;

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
