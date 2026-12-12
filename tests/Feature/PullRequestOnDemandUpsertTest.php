<?php

use App\Jobs\PollPrCommandsJob;
use App\Jobs\ReviewPullRequestJob;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Services\Commands\AskCommandHandler;
use App\Services\Commands\CommandParser;
use App\Services\Commands\CommandStateService;
use App\Services\Commands\HelpCommandHandler;
use App\Services\Commands\UpdateCommandHandler;
use App\Services\GitHub\GitHubCommentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;

function pullPayload(int $number, string $sha = 'sha-on-demand'): array
{
    return [
        'number' => $number,
        'head' => ['sha' => $sha],
        'state' => 'open',
        'draft' => false,
    ];
}

it('upserts a pull request missing from the database before dispatching update', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['full_name' => 'acme/api']);
    Http::fake([
        'https://api.github.com/repos/acme/api/pulls/42' => Http::response(pullPayload(42), 200),
    ]);

    $pr = new PullRequest(['repository_id' => $repository->id, 'number' => 42]);

    app(UpdateCommandHandler::class)->handle($pr);

    $persisted = PullRequest::where('repository_id', $repository->id)->where('number', 42)->first();

    expect($persisted)->not->toBeNull()
        ->and($persisted->head_sha)->toBe('sha-on-demand');

    Queue::assertPushed(ReviewPullRequestJob::class, function (ReviewPullRequestJob $job) use ($persisted): bool {
        return $job->pullRequestId === $persisted->id && $job->force === true;
    });
});

it('does not call github when the pull request is already persisted', function () {
    Queue::fake();
    Http::fake();
    $pr = PullRequest::factory()->create();

    app(UpdateCommandHandler::class)->handle($pr);

    Http::assertNothingSent();
    Queue::assertPushed(ReviewPullRequestJob::class, 1);
});

it('recovers a pull request row removed while listing comments', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['full_name' => 'acme/api']);
    $pr = PullRequest::factory()->create([
        'repository_id' => $repository->id,
        'number' => 42,
        'state' => 'open',
    ]);

    Http::fake([
        'https://api.github.com/repos/acme/api/pulls/42' => Http::response(pullPayload(42), 200),
    ]);

    $comment = [
        'id' => 100,
        'body' => '/update',
        'user' => ['login' => 'alice'],
        'author_association' => 'OWNER',
    ];

    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->once()->andReturnUsing(function () use ($pr, $comment): array {
        $pr->delete();

        return [$comment];
    });
    $mock->shouldReceive('addEyesReaction')->once();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($repository->id))->handle(
        app(CommandParser::class),
        app(CommandStateService::class),
        app(HelpCommandHandler::class),
        app(UpdateCommandHandler::class),
        app(AskCommandHandler::class),
    );

    expect(PullRequest::where('repository_id', $repository->id)->where('number', 42)->exists())->toBeTrue();
    Queue::assertPushed(ReviewPullRequestJob::class, fn (ReviewPullRequestJob $job): bool => $job->force === true);
});

it('does not sync or list commands for a paused repository', function () {
    Queue::fake();
    Http::fake();
    $repository = Repository::factory()->create([
        'full_name' => 'acme/api',
        'paused_until' => now()->addMinutes(10),
    ]);

    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->never();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($repository->id))->handle(
        app(CommandParser::class),
        app(CommandStateService::class),
        app(HelpCommandHandler::class),
        app(UpdateCommandHandler::class),
        app(AskCommandHandler::class),
    );

    Http::assertNothingSent();
    Queue::assertNothingPushed();
});
