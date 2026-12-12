<?php

use App\Jobs\PollRepositoryJob;
use App\Jobs\ReviewPullRequestJob;
use App\Models\AgentSetting;
use App\Models\GithubConnection;
use App\Models\PullRequest;
use App\Models\Repository;
use Illuminate\Http\Client\Request;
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

it('enqueues review when the repository inherits an enabled agent setting', function () {
    Queue::fake();
    $connection = GithubConnection::factory()->create();
    AgentSetting::factory()->create(['user_id' => $connection->user_id, 'auto_review' => true]);
    $repo = Repository::factory()->create([
        'github_connection_id' => $connection->id,
        'auto_review_on_update' => null,
    ]);
    $pr = ['number' => 1, 'head' => ['sha' => 'sha1'], 'state' => 'open', 'draft' => false];
    Http::fake(['https://api.github.com/repos/*' => Http::response([$pr], 200, ['ETag' => 'W/"x"'])]);

    (new PollRepositoryJob($repo->id))->handle();

    Queue::assertPushedOn('reviews', ReviewPullRequestJob::class);
});

it('does not enqueue review when the repository inherits a disabled agent setting', function () {
    Queue::fake();
    $connection = GithubConnection::factory()->create();
    AgentSetting::factory()->create(['user_id' => $connection->user_id, 'auto_review' => false]);
    $repo = Repository::factory()->create([
        'github_connection_id' => $connection->id,
        'auto_review_on_update' => null,
    ]);
    $pr = ['number' => 1, 'head' => ['sha' => 'sha1'], 'state' => 'open', 'draft' => false];
    Http::fake(['https://api.github.com/repos/*' => Http::response([$pr], 200, ['ETag' => 'W/"x"'])]);

    (new PollRepositoryJob($repo->id))->handle();

    Queue::assertNothingPushed();
});

it('enqueues review when the repository overrides a disabled agent setting', function () {
    Queue::fake();
    $connection = GithubConnection::factory()->create();
    AgentSetting::factory()->create(['user_id' => $connection->user_id, 'auto_review' => false]);
    $repo = Repository::factory()->create([
        'github_connection_id' => $connection->id,
        'auto_review_on_update' => true,
    ]);
    $pr = ['number' => 1, 'head' => ['sha' => 'sha1'], 'state' => 'open', 'draft' => false];
    Http::fake(['https://api.github.com/repos/*' => Http::response([$pr], 200, ['ETag' => 'W/"x"'])]);

    (new PollRepositoryJob($repo->id))->handle();

    Queue::assertPushedOn('reviews', ReviewPullRequestJob::class);
});

it('requests the most recently updated pulls first with 100 per page', function () {
    Queue::fake();
    $repo = Repository::factory()->create();
    Http::fake(['https://api.github.com/repos/*' => Http::response([], 200)]);

    (new PollRepositoryJob($repo->id))->handle();

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/pulls')
            && ($query['state'] ?? null) === 'open'
            && ($query['sort'] ?? null) === 'updated'
            && ($query['direction'] ?? null) === 'desc'
            && ($query['per_page'] ?? null) === '100';
    });
});

it('paginates so open pulls beyond the first page are synced', function () {
    Queue::fake();
    $repo = Repository::factory()->create();
    $pull = fn (int $number): array => [
        'number' => $number,
        'head' => ['sha' => 'sha'.$number],
        'state' => 'open',
        'draft' => false,
    ];

    Http::fake(function (Request $request) use ($pull) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $page = (int) ($query['page'] ?? 1);

        if ($page === 1) {
            return Http::response(array_map($pull, range(1, 100)), 200, ['ETag' => 'W/"p1"']);
        }

        if ($page === 2) {
            return Http::response([$pull(101)], 200);
        }

        return Http::response([], 200);
    });

    (new PollRepositoryJob($repo->id))->handle();

    expect(PullRequest::where('repository_id', $repo->id)->count())->toBe(101);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'page=2'));
});

it('caps pagination at the configured max pages', function () {
    Queue::fake();
    config(['reviewraven.poll_max_pages' => 2]);
    $repo = Repository::factory()->create();
    $pull = fn (int $number): array => [
        'number' => $number,
        'head' => ['sha' => 'sha'.$number],
        'state' => 'open',
        'draft' => false,
    ];

    Http::fake(fn (Request $request) => Http::response(array_map($pull, range(1, 100)), 200));

    (new PollRepositoryJob($repo->id))->handle();

    Http::assertSentCount(2);
});
