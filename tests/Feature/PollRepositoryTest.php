<?php

use App\Jobs\PollRepositoryJob;
use App\Jobs\ReviewPullRequestJob;
use App\Models\Repository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('does not enqueue reviews on 304', function () {
    Queue::fake();
    $repo = Repository::factory()->create(['pulls_etag' => 'W/"abc"']);
    Http::fake(['https://api.github.com/repos/*' => Http::response(null, 304, ['ETag' => 'W/"abc"'])]);

    (new PollRepositoryJob($repo->id))->handle();

    Queue::assertNothingPushed();
    expect($repo->fresh()->last_polled_at)->not->toBeNull();
});

it('enqueues review on 200 with new sha', function () {
    Queue::fake();
    $repo = Repository::factory()->create();
    $pr = ['number' => 1, 'head' => ['sha' => 'sha1'], 'state' => 'open', 'draft' => false];
    Http::fake(['https://api.github.com/repos/*' => Http::response([$pr], 200, ['ETag' => 'W/"x"'])]);

    (new PollRepositoryJob($repo->id))->handle();

    Queue::assertPushedOn('reviews', ReviewPullRequestJob::class);
});

it('stores paused_until on 403 with Retry-After', function () {
    $repo = Repository::factory()->create();
    Http::fake(['https://api.github.com/repos/*' => Http::response(['message' => 'rate limited'], 403, ['Retry-After' => '60'])]);

    (new PollRepositoryJob($repo->id))->handle();

    expect($repo->fresh()->paused_until)->not->toBeNull();
});

it('does not enqueue review when auto review is disabled', function () {
    Queue::fake();
    $repo = Repository::factory()->create(['auto_review_on_update' => false]);
    $pr = ['number' => 1, 'head' => ['sha' => 'sha1'], 'state' => 'open', 'draft' => false];
    Http::fake(['https://api.github.com/repos/*' => Http::response([$pr], 200, ['ETag' => 'W/"x"'])]);

    (new PollRepositoryJob($repo->id))->handle();

    Queue::assertNothingPushed();
});
