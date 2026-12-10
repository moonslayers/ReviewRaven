<?php

use App\Jobs\PollRepositoryJob;
use App\Jobs\ReviewPullRequestJob;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('PollRepositoryJob implements ShouldBeUnique with uniqueId per repo', function () {
    $job = new PollRepositoryJob(42);
    expect($job)->toBeInstanceOf(ShouldBeUnique::class);
    expect($job->uniqueId())->toBe('42');
});

it('schedule has withoutOverlapping', function () {
    $content = file_get_contents(base_path('routes/console.php'));
    expect($content)->toContain('withoutOverlapping');
});

it('does not enqueue on 304', function () {
    Queue::fake();
    $repo = Repository::factory()->create(['pulls_etag' => 'W/"abc"']);
    Http::fake(['https://api.github.com/repos/*' => Http::response(null, 304, ['ETag' => 'W/"abc"'])]);

    (new PollRepositoryJob($repo->id))->handle();

    Queue::assertNothingPushed();
});

it('enqueues on 200', function () {
    Queue::fake();
    $repo = Repository::factory()->create();
    $pr = ['number' => 1, 'head' => ['sha' => 'sha1'], 'state' => 'open', 'draft' => false];
    Http::fake(['https://api.github.com/repos/*' => Http::response([$pr], 200, ['ETag' => 'W/"x"'])]);

    (new PollRepositoryJob($repo->id))->handle();

    Queue::assertPushed(ReviewPullRequestJob::class);
});

it('stores paused_until on 403 with Retry-After', function () {
    $repo = Repository::factory()->create();
    Http::fake(['https://api.github.com/repos/*' => Http::response(['message' => 'rate limited'], 403, ['Retry-After' => '60'])]);

    (new PollRepositoryJob($repo->id))->handle();

    expect($repo->fresh()->paused_until)->not->toBeNull();
});
