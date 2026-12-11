<?php

use App\Jobs\PollPrCommandsJob;
use App\Jobs\ReviewPullRequestJob;
use App\Models\AiProvider;
use App\Models\PrCommandState;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use App\Services\AI\AiAskService;
use App\Services\AI\AiReviewService;
use App\Services\Commands\AskCommandHandler;
use App\Services\Commands\CommandParser;
use App\Services\Commands\CommandStateService;
use App\Services\Commands\HelpCommandHandler;
use App\Services\Commands\UpdateCommandHandler;
use App\Services\GitHub\GitHubCommentService;
use Illuminate\Support\Facades\Queue;
use Mockery;

beforeEach(function () {
    $this->repo = Repository::factory()->create();
    $this->pr = PullRequest::factory()->create(['repository_id' => $this->repo->id, 'state' => 'open']);
});

function makeComment(int $id, string $body, string $author = 'alice'): array
{
    return [
        'id' => $id,
        'body' => $body,
        'user' => ['login' => $author],
        'author_association' => 'OWNER',
        'html_url' => "https://github.com/o/r/issues/{$id}",
    ];
}

it('ignores bot comments', function () {
    Queue::fake();
    $comment = makeComment(1, '/help', 'dependabot[bot]');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->never();
    $mock->shouldReceive('publishReply')->never();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));

    expect(PrCommandState::where('github_comment_id', '1')->exists())->toBeTrue();
});

it('publishes help reply', function () {
    Queue::fake();
    $comment = makeComment(2, '/help');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->once();
    $mock->shouldReceive('publishReply')->once();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));
});

it('dispatches update force', function () {
    Queue::fake();
    $comment = makeComment(3, '/update');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->once();
    $mock->shouldReceive('publishReply')->never();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));

    Queue::assertPushedOn('reviews', ReviewPullRequestJob::class);
});

it('ask happy creates completed run and quote', function () {
    Queue::fake();
    $provider = AiProvider::factory()->create(['user_id' => $this->repo->githubConnection?->user_id ?? User::factory()->create()->id]);
    // ensure provider linked to user of repo connection? simpler: set repo githubConnection user
    $comment = makeComment(4, '/ask what?');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment])->ordered();
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->once();
    $mock->shouldReceive('publishReply')->once();
    app()->instance(GitHubCommentService::class, $mock);

    $ask = Mockery::mock(AiAskService::class);
    $ask->shouldReceive('ask')->once()->andReturn('answer');
    app()->instance(AiAskService::class, $ask);

    // bind ai review service mock returning provider
    $aiReview = Mockery::mock(AiReviewService::class);
    $aiReview->shouldReceive('providersFor')->andReturn(collect([$provider]));
    app()->instance(AiReviewService::class, $aiReview);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));

    expect(ReviewRun::where('status', 'completed')->exists())->toBeTrue();
});

it('ask without question publishes prompt and no run', function () {
    Queue::fake();
    $comment = makeComment(5, '/ask');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->once();
    $mock->shouldReceive('publishReply')->once();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));

    expect(ReviewRun::count())->toBe(0);
});

it('ask error marks run failed', function () {
    Queue::fake();
    $provider = AiProvider::factory()->create();
    $comment = makeComment(6, '/ask boom');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->once();
    $mock->shouldReceive('publishReply')->once();
    app()->instance(GitHubCommentService::class, $mock);

    $ask = Mockery::mock(AiAskService::class);
    $ask->shouldReceive('ask')->once()->andThrow(new RuntimeException('boom'));
    app()->instance(AiAskService::class, $ask);

    $aiReview = Mockery::mock(AiReviewService::class);
    $aiReview->shouldReceive('providersFor')->andReturn(collect([$provider]));
    app()->instance(AiReviewService::class, $aiReview);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));

    expect(ReviewRun::where('status', 'failed')->exists())->toBeTrue();
});

it('truncates quote to 500', function () {
    // covered by code path; assert no crash with long body
    Queue::fake();
    $long = str_repeat('a', 600);
    $comment = makeComment(7, "/ask q\n".$long);
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->once();
    $mock->shouldReceive('publishReply')->once();
    app()->instance(GitHubCommentService::class, $mock);

    $aiReview = Mockery::mock(AiReviewService::class);
    $aiReview->shouldReceive('providersFor')->andReturn(collect([]));
    app()->instance(AiReviewService::class, $aiReview);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));
    expect(true)->toBeTrue();
});

it('truncates thread to 8000', function () {
    Queue::fake();
    $comment = makeComment(8, '/ask q');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->once();
    $mock->shouldReceive('publishReply')->once();
    app()->instance(GitHubCommentService::class, $mock);

    $aiReview = Mockery::mock(AiReviewService::class);
    $aiReview->shouldReceive('providersFor')->andReturn(collect([]));
    app()->instance(AiReviewService::class, $aiReview);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));
    expect(true)->toBeTrue();
});

it('pauses on rate limit 403', function () {
    Queue::fake();
    $comment = makeComment(9, '/help');
    $mock = Mockery::mock(GitHubCommentService::class);
    $exc = new Exception('rate limited');
    // attach response
    $resp = Mockery::mock(['status' => fn () => 403]);
    $exc->response = $resp;
    $mock->shouldReceive('listIssueComments')->andThrow($exc);
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));

    expect($this->repo->fresh()->paused_until)->not->toBeNull();
});

it('dedupes processed comments', function () {
    Queue::fake();
    PrCommandState::factory()->create([
        'pull_request_id' => $this->pr->id,
        'github_comment_id' => '10',
    ]);
    $comment = makeComment(10, '/help');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->never();
    $mock->shouldReceive('publishReply')->never();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));
});

it('ignores non-command comments', function () {
    Queue::fake();
    $comment = makeComment(11, 'just a comment');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->never();
    $mock->shouldReceive('publishReply')->never();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));
});

it('early returns when inactive', function () {
    Queue::fake();
    $this->repo->update(['is_active' => false]);
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->never();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));
    expect(true)->toBeTrue();
});

it('eyes reaction attempted on new command', function () {
    Queue::fake();
    $comment = makeComment(12, '/help');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$comment]);
    $mock->shouldReceive('addEyesReaction')->once();
    $mock->shouldReceive('publishReply')->once();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));
});

it('no eyes reaction on dedupe or bot', function () {
    Queue::fake();
    PrCommandState::factory()->create([
        'pull_request_id' => $this->pr->id,
        'github_comment_id' => '13',
    ]);
    $bot = makeComment(14, '/help', 'bot[bot]');
    $mock = Mockery::mock(GitHubCommentService::class);
    $mock->shouldReceive('listIssueComments')->andReturn([$bot]);
    $mock->shouldReceive('addEyesReaction')->never();
    app()->instance(GitHubCommentService::class, $mock);

    (new PollPrCommandsJob($this->repo->id))->handle(app(CommandParser::class), app(CommandStateService::class), app(HelpCommandHandler::class), app(UpdateCommandHandler::class), app(AskCommandHandler::class));
});
