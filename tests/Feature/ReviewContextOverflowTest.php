<?php

use App\Jobs\ReviewPullRequestJob;
use App\Models\AgentSetting;
use App\Models\AiProvider;
use App\Models\GithubConnection;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Services\AI\AiReviewService;
use App\Services\GitHub\GitHubFileService;
use App\Services\ReviewPublisher;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

function overflowReadyPullRequest(string $fullName = 'acme/widgets', int $number = 11): array
{
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->create(['user_id' => $user->id, 'token' => 'ghp_test']);
    $repository = Repository::factory()->create([
        'github_connection_id' => $connection->id,
        'full_name' => $fullName,
        'default_branch' => 'main',
    ]);
    AiProvider::factory()->create(['user_id' => $user->id, 'is_active' => true, 'priority' => 0, 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-4o-mini']);
    AgentSetting::factory()->create(['user_id' => $user->id]);
    $pr = PullRequest::factory()->create([
        'repository_id' => $repository->id,
        'number' => $number,
        'head_sha' => 'newsha',
        'last_reviewed_sha' => 'newsha',
        'review_status' => 'pending',
    ]);

    return [$pr, $repository];
}

/**
 * @param  array<int, array<string, mixed>>  $findings
 * @return array<string, mixed>
 */
function reviewSuccessPayload(array $findings = [], int $promptTokens = 10): array
{
    return [
        'model' => 'gpt-4o-mini',
        'choices' => [['message' => ['content' => json_encode([
            'summary' => 'Resumen.',
            'score' => 90,
            'estimated_effort' => 1,
            'relevant_tests' => 'Yes',
            'security_concerns' => 'No',
            'possible_issues' => 'Ninguno.',
            'key_issues_to_review' => [],
            'findings' => $findings,
        ])]]],
        'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => 5],
    ];
}

function chatCallCount(): int
{
    return collect(Http::recorded())
        ->filter(fn ($pair): bool => str_contains($pair[0]->url(), '/chat/completions'))
        ->count();
}

it('compacts context on overflow then completes review', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->create(['user_id' => $user->id, 'token' => 'ghp_test']);
    $repository = Repository::factory()->create(['github_connection_id' => $connection->id, 'full_name' => 'acme/widgets']);
    AiProvider::factory()->create(['user_id' => $user->id, 'is_active' => true, 'priority' => 0, 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-4o-mini']);
    AgentSetting::factory()->create(['user_id' => $user->id]);
    $pr = PullRequest::factory()->create([
        'repository_id' => $repository->id,
        'number' => 7,
        'head_sha' => 'newsha',
        'last_reviewed_sha' => 'oldsha',
        'review_status' => 'pending',
    ]);

    $reviewJson = json_encode([
        'summary' => 'Resumen.',
        'score' => 91,
        'estimated_effort' => 1,
        'relevant_tests' => 'Yes',
        'security_concerns' => 'No',
        'possible_issues' => 'Ninguno.',
        'key_issues_to_review' => [],
        'findings' => [],
    ]);

    $compaction = [
        'model' => 'gpt-4o-mini',
        'choices' => [['message' => ['content' => '{"status":"ok","paths_touched":[],"decisions":[],"blockers":[]}']]],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
    ];
    $success = [
        'model' => 'gpt-4o-mini',
        'choices' => [['message' => ['content' => $reviewJson]]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ];

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/*' => Http::response('', 404),
        'https://api.github.com/repos/acme/widgets/pulls/7' => Http::response("diff --git a/src/Foo.php b/src/Foo.php\n+return 1;\n", 200),
        'https://api.openai.com/v1/chat/completions' => Http::sequence()
            ->push('context length exceeded', 413)
            ->push($compaction, 200)
            ->push($success, 200),
        'https://api.github.com/repos/acme/widgets/pulls/7/reviews' => Http::response(['id' => 777], 201),
    ]);

    (new ReviewPullRequestJob($pr->id))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class),
    );

    expect($pr->fresh()->github_review_id)->toBe('777');
});

it('chunks the diff when it exceeds the context budget instead of truncating it', function () {
    config(['reviewraven.context_max_full_diff_chars' => 60]);

    $user = User::factory()->create();
    $connection = GithubConnection::factory()->create(['user_id' => $user->id, 'token' => 'ghp_test']);
    $repository = Repository::factory()->create(['github_connection_id' => $connection->id, 'full_name' => 'acme/widgets', 'default_branch' => 'main']);
    AiProvider::factory()->create(['user_id' => $user->id, 'is_active' => true, 'priority' => 0, 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-4o-mini']);
    AgentSetting::factory()->create(['user_id' => $user->id]);
    $pr = PullRequest::factory()->create([
        'repository_id' => $repository->id,
        'number' => 9,
        'head_sha' => 'newsha',
        'last_reviewed_sha' => 'newsha',
        'review_status' => 'pending',
    ]);

    $reviewJson = json_encode([
        'summary' => 'Resumen.',
        'score' => 90,
        'estimated_effort' => 1,
        'relevant_tests' => 'Yes',
        'security_concerns' => 'No',
        'possible_issues' => 'Ninguno.',
        'key_issues_to_review' => [],
        'findings' => [],
    ]);
    $success = [
        'model' => 'gpt-4o-mini',
        'choices' => [['message' => ['content' => $reviewJson]]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ];

    $diff = "diff --git a/src/A.php b/src/A.php\n+return 1;\n\ndiff --git a/src/B.php b/src/B.php\n+return 2;\n";

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/*' => Http::response($diff, 200),
        'https://api.openai.com/v1/chat/completions' => Http::sequence()
            ->push($success, 200)
            ->push($success, 200),
        'https://api.github.com/repos/acme/widgets/pulls/9/reviews' => Http::response(['id' => 888], 201),
    ]);

    (new ReviewPullRequestJob($pr->id))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class),
    );

    expect($pr->fresh()->github_review_id)->toBe('888');
    Http::assertSentCount(4);
});

it('groups small files into few chunks instead of one chunk per file', function () {
    config([
        'reviewraven.context_max_full_diff_chars' => 300,
        'reviewraven.context_chunk_max_chars' => 300,
    ]);

    [$pr] = overflowReadyPullRequest(number: 11);

    $diff = '';
    for ($i = 1; $i <= 12; $i++) {
        $diff .= "diff --git a/src/F{$i}.php b/src/F{$i}.php\n+return {$i};\n\n";
    }

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/*' => Http::response($diff, 200),
        'https://api.openai.com/v1/chat/completions' => Http::response(reviewSuccessPayload(), 200),
        'https://api.github.com/repos/acme/widgets/pulls/11/reviews' => Http::response(['id' => 991], 201),
    ]);

    (new ReviewPullRequestJob($pr->id))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class),
    );

    expect($pr->fresh()->github_review_id)->toBe('991')
        ->and(chatCallCount())->toBeGreaterThan(1)
        ->and(chatCallCount())->toBeLessThanOrEqual(4);
});

it('splits a single oversized file instead of failing with context overflow after chunking', function () {
    config([
        'reviewraven.context_max_full_diff_chars' => 400,
        'reviewraven.context_chunk_max_chars' => 400,
    ]);

    [$pr] = overflowReadyPullRequest(number: 12);

    $diff = "diff --git a/src/Big.php b/src/Big.php\n--- a/src/Big.php\n+++ b/src/Big.php\n@@ -1,80 +1,80 @@\n";
    for ($i = 1; $i <= 80; $i++) {
        $diff .= "+line {$i} of a very long hunk that should be split\n";
    }

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/*' => Http::response($diff, 200),
        'https://api.openai.com/v1/chat/completions' => Http::response(reviewSuccessPayload(), 200),
        'https://api.github.com/repos/acme/widgets/pulls/12/reviews' => Http::response(['id' => 992], 201),
    ]);

    (new ReviewPullRequestJob($pr->id))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class),
    );

    expect($pr->fresh()->github_review_id)->toBe('992')
        ->and(chatCallCount())->toBeGreaterThan(1);
});

it('keeps the partial result when one chunk fails', function () {
    config([
        'reviewraven.context_max_full_diff_chars' => 60,
        'reviewraven.context_chunk_max_chars' => 60,
    ]);

    [$pr] = overflowReadyPullRequest(number: 13);

    $diff = "diff --git a/src/A.php b/src/A.php\n+return 1;\n\ndiff --git a/src/B.php b/src/B.php\n+return 2;\n";

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/*' => Http::response($diff, 200),
        'https://api.openai.com/v1/chat/completions' => Http::sequence()
            ->push(reviewSuccessPayload([['path' => 'src/A.php', 'line' => 1, 'severity' => 'warning', 'body' => 'First issue']]), 200)
            ->push('invalid request', 400),
        'https://api.github.com/repos/acme/widgets/pulls/13/reviews' => Http::response(['id' => 993], 201),
    ]);

    (new ReviewPullRequestJob($pr->id))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class),
    );

    expect($pr->fresh()->github_review_id)->toBe('993')
        ->and(chatCallCount())->toBe(2);
});

it('dedupes findings repeated across chunks by cause', function () {
    config([
        'reviewraven.context_max_full_diff_chars' => 60,
        'reviewraven.context_chunk_max_chars' => 60,
    ]);

    [$pr] = overflowReadyPullRequest(number: 14);
    $provider = AiProvider::where('is_active', true)->firstOrFail();
    $settings = AgentSetting::firstOrFail();

    $finding = ['path' => 'src/A.php', 'line' => 1, 'severity' => 'warning', 'body' => 'Repeated issue', 'type' => 'bug'];
    $diff = "diff --git a/src/A.php b/src/A.php\n+return 1;\n\ndiff --git a/src/B.php b/src/B.php\n+return 2;\n";

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/*' => Http::response($diff, 200),
        'https://api.openai.com/v1/chat/completions' => Http::response(reviewSuccessPayload([$finding]), 200),
    ]);

    $result = app(AiReviewService::class)->reviewChunked(
        $pr,
        $settings,
        $provider,
        new GitHubFileService('ghp_test'),
    );

    expect($result['findings'])->toHaveCount(1)
        ->and($result['meta'])->toHaveKey('chunked')
        ->and($result['meta'])->not->toHaveKey('compacted');
});

it('detects context overflow on 400/422 but not rate limits', function () {
    $exception = fn (string $body, int $status) => new RequestException(
        new Illuminate\Http\Client\Response(new Response($status, [], $body))
    );

    $overflow400 = $exception('maximum context length exceeded', 400);
    $overflow422 = $exception('prompt is too long for this model', 422);
    $rateLimit = $exception('rate limit exceeded: too many tokens per minute', 429);
    $generic400 = $exception('invalid request body', 400);

    expect(AiReviewService::isContextOverflowError($overflow400))->toBeTrue()
        ->and(AiReviewService::isContextOverflowError($overflow422))->toBeTrue()
        ->and(AiReviewService::isContextOverflowError($rateLimit))->toBeFalse()
        ->and(AiReviewService::isContextOverflowError($generic400))->toBeFalse();
});

it('stops chunked review at the global deadline and publishes the partial result', function () {
    config([
        'reviewraven.context_max_full_diff_chars' => 60,
        'reviewraven.context_chunk_max_chars' => 60,
        'reviewraven.ai_deadline_seconds' => 10,
    ]);

    [$pr] = overflowReadyPullRequest(number: 15);
    $diff = "diff --git a/src/A.php b/src/A.php\n+return 1;\n\ndiff --git a/src/B.php b/src/B.php\n+return 2;\n";

    Carbon::setTestNow(Carbon::parse('2026-01-01 00:00:00'));

    try {
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($diff) {
            if (str_contains($request->url(), '/chat/completions')) {
                Carbon::setTestNow(now()->addSeconds(30));

                return Http::response(reviewSuccessPayload(), 200);
            }
            if (str_contains($request->url(), '/compare/')) {
                return Http::response($diff, 200);
            }

            return Http::response(['id' => 994], 201);
        });

        (new ReviewPullRequestJob($pr->id))->handle(
            app(AiReviewService::class),
            app(ReviewPublisher::class),
        );

        expect($pr->fresh()->github_review_id)->toBe('994')
            ->and(chatCallCount())->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});
