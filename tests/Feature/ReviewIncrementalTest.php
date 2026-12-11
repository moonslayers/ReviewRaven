<?php

use App\Enums\ReviewCommentStatus;
use App\Jobs\PollRepositoryJob;
use App\Jobs\ReviewPullRequestJob;
use App\Models\AiProvider;
use App\Models\GithubConnection;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewComment;
use App\Models\ReviewRun;
use App\Models\User;
use App\Services\AI\AiReviewService;
use App\Services\ReviewPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * @param  array<string, mixed>  $overrides
 */
function fakeGithubPublisher(array $overrides = []): void
{
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($overrides) {
        $url = $request->url();

        if (str_contains($url, '/reviews/') && $request->method() === 'PUT') {
            return Http::response($overrides['review'] ?? ['id' => 555], 200);
        }
        if (str_ends_with($url, '/reviews') && $request->method() === 'POST') {
            return Http::response($overrides['review'] ?? ['id' => 555], 201);
        }

        return Http::response([], 200);
    });
}

function builderPullRequest(string $headSha = 'newsha'): PullRequest
{
    $repository = Repository::factory()->create(['full_name' => 'acme/widgets']);

    return PullRequest::factory()->create([
        'repository_id' => $repository->id,
        'number' => 1,
        'head_sha' => $headSha,
        'last_reviewed_sha' => 'oldsha',
        'review_status' => 'pending',
    ]);
}

/**
 * Returns the body of the first request matching the method and URL fragment.
 */
function sentReviewBody(string $method, string $urlFragment): string
{
    $body = '';
    Http::assertSent(function (Request $request) use ($method, $urlFragment, &$body) {
        if ($request->method() === $method && str_contains($request->url(), $urlFragment)) {
            $body = (string) ($request['body'] ?? '');

            return true;
        }

        return false;
    });

    return $body;
}

it('creates a single versioned principal review on first publication', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest('abcdef1234567890');

    app(ReviewPublisher::class)->publishInitial(
        $pr,
        'ghp_test',
        'Resumen general.',
        [['path' => 'src/foo.php', 'line' => 2, 'severity' => 'error', 'body' => 'Null check missing', 'suggestion' => 'if ($x === null) { return; }']],
        'COMMENT',
        10,
        null,
        null,
        [
            'score' => 82,
            'estimated_effort' => 2,
            'relevant_tests' => 'No',
            'security_concerns' => 'No',
            'possible_issues' => '',
            'key_issues_to_review' => [['path' => 'src/foo.php', 'line' => 2, 'title' => 'Null check missing', 'why' => 'Null dereference.']],
        ],
    );

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/pulls/1/reviews')
        && ($request['comments'] ?? null) === []);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/pulls/1/comments'));

    $body = sentReviewBody('POST', '/pulls/1/reviews');
    expect($body)->toContain('Versión v1')
        ->toContain('abcdef1')
        ->toMatch('/\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC/')
        ->toContain('### 🧭 PR Reviewer Guide')
        ->toContain('| ⏱️ Estimated effort | 🔵🔵⚪⚪⚪ (2/5) |')
        ->toContain('| 🧪 Relevant tests | No |')
        ->toContain('| 🔒 Security concerns | ✅ No |')
        ->toContain('| 🎯 Score | 82/100 |')
        ->toContain('<summary>📁 src/foo.php')
        ->toContain('<summary>🛠️ Proposed fix</summary>')
        ->toContain('```suggestion')
        ->and(substr_count($body, '```prompt'))->toBe(1)
        ->and(strpos($body, '<summary>🗂️ Datos estructurados</summary>'))->toBeLessThan(strpos($body, '```yaml'));

    expect(ReviewComment::count())->toBe(1)
        ->and(ReviewComment::first()->github_comment_id)->toBeNull()
        ->and(ReviewComment::first()->status)->toBe(ReviewCommentStatus::Active)
        ->and($pr->fresh()->review_version)->toBe(1);
});

it('updates the existing review instead of duplicating the principal', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest();
    $pr->update(['github_review_id' => '555', 'review_version' => 1]);

    app(ReviewPublisher::class)->publishUpdate(
        $pr,
        'ghp_test',
        'Resumen actualizado.',
        [['path' => 'src/foo.php', 'line' => 2, 'severity' => 'error', 'body' => 'first']],
        'COMMENT',
        10,
        null,
        null,
        [
            'score' => 70,
            'estimated_effort' => 3,
            'relevant_tests' => 'Yes',
            'security_concerns' => 'Posible fuga de datos.',
            'ticket_compliance' => 'Cumple el ticket #6.',
        ],
    );

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && str_contains($request->url(), '/reviews/555'));
    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls/1/reviews'));
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/pulls/1/comments'));
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/graphql'));

    $body = sentReviewBody('PUT', '/reviews/555');
    expect($body)->toContain('Versión v2')
        ->toContain('Cambios desde v1')
        ->toContain('✅ Resueltos')
        ->toContain('| ⏱️ Estimated effort | 🔵🔵🔵⚪⚪ (3/5) |')
        ->toContain('| 🧪 Relevant tests | ✅ Yes |')
        ->toContain('| 🔒 Security concerns | ⚠️ Posible fuga de datos. |')
        ->toContain('| 🎫 Ticket compliance | Cumple el ticket #6. |')
        ->toContain('| 🎯 Score | 70/100 |')
        ->and(substr_count($body, '```prompt'))->toBe(1)
        ->and($pr->fresh()->github_review_id)->toBe('555')
        ->and($pr->fresh()->review_version)->toBe(2);
});

it('does not create a run when a run is already in progress for the same sha', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest('newsha');
    ReviewRun::factory()->create([
        'pull_request_id' => $pr->id,
        'status' => 'running',
        'head_sha' => 'newsha',
    ]);

    (new ReviewPullRequestJob($pr->id))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class),
    );

    expect($pr->reviewRuns()->count())->toBe(1);
    Http::assertNothingSent();
});

it('tracks findings differentially on update without inline API', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest();
    $pr->update(['github_review_id' => '555', 'review_version' => 1]);

    $vigente = ReviewComment::factory()->create([
        'pull_request_id' => $pr->id,
        'review_run_id' => null,
        'path' => 'src/foo.php',
        'line' => 2,
        'body_hash' => hash('sha256', 'vigente body'),
        'commit_sha' => 'oldsha',
        'status' => 'active',
    ]);
    $cambiado = ReviewComment::factory()->create([
        'pull_request_id' => $pr->id,
        'review_run_id' => null,
        'github_comment_id' => '8001',
        'path' => 'src/foo.php',
        'line' => 3,
        'body_hash' => hash('sha256', 'old body'),
        'commit_sha' => 'oldsha',
        'status' => 'active',
    ]);
    $obsoleto = ReviewComment::factory()->create([
        'pull_request_id' => $pr->id,
        'review_run_id' => null,
        'path' => 'src/foo.php',
        'line' => 5,
        'body_hash' => hash('sha256', 'obsolete body'),
        'commit_sha' => 'oldsha',
        'status' => 'active',
    ]);

    app(ReviewPublisher::class)->publishUpdate(
        $pr,
        'ghp_test',
        'updated summary',
        [
            ['path' => 'src/foo.php', 'line' => 2, 'severity' => 'info', 'body' => 'vigente body'],
            ['path' => 'src/foo.php', 'line' => 3, 'severity' => 'warning', 'body' => 'new body'],
            ['path' => 'src/foo.php', 'line' => 4, 'severity' => 'error', 'body' => 'brand new'],
        ],
        'COMMENT',
        10,
    );

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls/1/comments'));
    Http::assertNotSent(fn (Request $request) => $request->method() === 'PATCH');
    Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/graphql'));

    expect($vigente->fresh()->status)->toBe(ReviewCommentStatus::Active)
        ->and($cambiado->fresh()->body_hash)->toBe(hash('sha256', 'new body'))
        ->and($cambiado->fresh()->status)->toBe(ReviewCommentStatus::Active)
        ->and($obsoleto->fresh()->status)->toBe(ReviewCommentStatus::Resolved)
        ->and(ReviewComment::where('path', 'src/foo.php')->where('line', 4)->where('status', 'active')->exists())->toBeTrue();

    $body = sentReviewBody('PUT', '/reviews/555');
    expect($body)->toContain('✅ Resueltos: `src/foo.php:5`');

    [$beforePrompt, $prompt] = explode('```prompt', $body, 2);
    expect($beforePrompt)->toContain('src/foo.php:5')
        ->and($prompt)->not->toContain('src/foo.php:5')
        ->toContain('src/foo.php:4');
});

it('matches duplicate active comments per line and resolves the leftovers', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest();
    $pr->update(['github_review_id' => '555', 'review_version' => 1]);

    $first = ReviewComment::factory()->create([
        'pull_request_id' => $pr->id,
        'review_run_id' => null,
        'path' => 'src/foo.php',
        'line' => 2,
        'body_hash' => hash('sha256', 'first body'),
        'commit_sha' => 'oldsha',
        'status' => 'active',
    ]);
    $second = ReviewComment::factory()->create([
        'pull_request_id' => $pr->id,
        'review_run_id' => null,
        'path' => 'src/foo.php',
        'line' => 2,
        'body_hash' => hash('sha256', 'second body'),
        'commit_sha' => 'oldsha',
        'status' => 'active',
    ]);

    app(ReviewPublisher::class)->publishUpdate(
        $pr,
        'ghp_test',
        'summary',
        [['path' => 'src/foo.php', 'line' => 2, 'severity' => 'error', 'body' => 'one finding']],
        'COMMENT',
        10,
    );

    expect($first->fresh()->status)->toBe(ReviewCommentStatus::Active)
        ->and($second->fresh()->status)->toBe(ReviewCommentStatus::Resolved)
        ->and(ReviewComment::count())->toBe(2);

    $body = sentReviewBody('PUT', '/reviews/555');
    expect($body)->toContain('♻️ Persistentes: `src/foo.php:2`')
        ->toContain('✅ Resueltos: `src/foo.php:2`');
});

it('marks fixed findings resolved without GraphQL', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest();
    $pr->update(['github_review_id' => '555', 'review_version' => 1]);

    $fixed = ReviewComment::factory()->create([
        'pull_request_id' => $pr->id,
        'review_run_id' => null,
        'github_comment_id' => '8001',
        'github_thread_id' => 'PRT_1',
        'path' => 'src/foo.php',
        'line' => 3,
        'body_hash' => hash('sha256', 'old body'),
        'commit_sha' => 'oldsha',
        'status' => 'active',
    ]);

    app(ReviewPublisher::class)->publishUpdate($pr, 'ghp_test', 'summary', [], 'COMMENT', 10);

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/graphql'));
    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls/1/comments'));

    $body = sentReviewBody('PUT', '/reviews/555');
    expect($fixed->fresh()->status)->toBe(ReviewCommentStatus::Resolved)
        ->and(ReviewComment::where('path', 'src/foo.php')->where('line', 3)->count())->toBe(1)
        ->and($body)->toContain('Versión v2')
        ->toContain('✅ Resueltos: `src/foo.php:3`')
        ->not->toContain('```prompt')
        ->not->toContain('Sin hallazgos pendientes.');
});

it('includes suggestion and file context in the single global prompt', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest();

    app(ReviewPublisher::class)->publishInitial(
        $pr,
        'ghp_test',
        'summary',
        [
            ['path' => 'src/foo.php', 'line' => 2, 'severity' => 'error', 'body' => 'First issue', 'suggestion' => 'return null;'],
            ['path' => 'src/bar.php', 'line' => 9, 'severity' => 'info', 'body' => 'Second issue'],
        ],
        'COMMENT',
        10,
    );

    $body = sentReviewBody('POST', '/pulls/1/reviews');
    expect(substr_count($body, '```prompt'))->toBe(1)
        ->and(substr_count($body, '<details>'))->toBe(3)
        ->and(substr_count($body, '<summary>📁 '))->toBe(2);

    $prompt = explode('```prompt', $body, 2)[1];
    expect($prompt)->toContain('1. src/foo.php:2 (error)')
        ->toContain('2. src/bar.php:9 (info)')
        ->toContain('Sugerencia: return null;')
        ->toContain('Archivos implicados: src/foo.php, src/bar.php');
});

it('keeps persistent findings active across updates', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest();
    $pr->update(['github_review_id' => '555', 'review_version' => 1]);

    $persistent = ReviewComment::factory()->create([
        'pull_request_id' => $pr->id,
        'review_run_id' => null,
        'path' => 'src/foo.php',
        'line' => 2,
        'body_hash' => hash('sha256', 'same body'),
        'commit_sha' => 'oldsha',
        'status' => 'active',
    ]);

    app(ReviewPublisher::class)->publishUpdate(
        $pr,
        'ghp_test',
        'summary',
        [['path' => 'src/foo.php', 'line' => 2, 'severity' => 'error', 'body' => 'same body']],
        'COMMENT',
        10,
    );

    $body = sentReviewBody('PUT', '/reviews/555');
    expect($persistent->fresh()->status)->toBe(ReviewCommentStatus::Active)
        ->and(ReviewComment::count())->toBe(1)
        ->and($body)->toContain('♻️ Persistentes: `src/foo.php:2`')
        ->toContain('✅ Resueltos: ninguno');
});

it('groups outside, duplicate, minor and nitpick findings into their own collapsible sections', function () {
    fakeGithubPublisher();
    $pr = builderPullRequest();

    app(ReviewPublisher::class)->publishInitial($pr, 'ghp_test', 'summary', [
        ['path' => 'src/a.php', 'line' => 1, 'severity' => 'info', 'type' => 'outside', 'body' => 'Outside issue'],
        ['path' => 'src/b.php', 'line' => 2, 'severity' => 'info', 'type' => 'minor', 'body' => 'Minor issue'],
        ['path' => 'src/c.php', 'line' => 3, 'severity' => 'warning', 'type' => 'bug', 'body' => 'Actionable issue'],
    ], 'COMMENT', 10);

    $body = sentReviewBody('POST', '/pulls/1/reviews');

    expect($body)->toContain('### ⚪ Outside diff (1)')
        ->toContain('### 🟡 Minor (1)')
        ->not->toContain('### 🔁 Duplicate')
        ->not->toContain('### 🟣 Nitpick')
        ->toContain('<summary>📁 src/c.php')
        ->not->toContain('<summary>📁 src/a.php')
        ->not->toContain('<summary>📁 src/b.php');
});

it('renders the model guide through the review job as a markdown table', function () {
    $user = User::factory()->create();
    $connection = GithubConnection::factory()->create(['user_id' => $user->id, 'token' => 'ghp_test']);
    $repository = Repository::factory()->create(['github_connection_id' => $connection->id, 'full_name' => 'acme/widgets']);
    AiProvider::factory()->create(['user_id' => $user->id, 'is_active' => true, 'priority' => 0]);
    $pr = PullRequest::factory()->create([
        'repository_id' => $repository->id,
        'number' => 7,
        'head_sha' => 'newsha',
        'last_reviewed_sha' => 'oldsha',
        'review_status' => 'pending',
    ]);

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/*' => Http::response('', 404),
        'https://api.github.com/repos/acme/widgets/pulls/7' => Http::response("diff --git a/src/Foo.php b/src/Foo.php\n+return 1;\n", 200),
        'https://api.openai.com/v1/chat/completions' => Http::response([
            'model' => 'gpt-4o-mini',
            'choices' => [['message' => ['content' => json_encode([
                'summary' => 'Resumen.',
                'score' => 91,
                'estimated_effort' => 1,
                'relevant_tests' => 'Yes',
                'security_concerns' => 'No',
                'possible_issues' => 'Ninguno.',
                'key_issues_to_review' => [['path' => 'src/Foo.php', 'line' => 1, 'title' => 'Foo', 'why' => 'Bar']],
                'findings' => [['path' => 'src/Foo.php', 'line' => 1, 'severity' => 'warning', 'type' => 'bug', 'body' => 'Bug.', 'suggestion' => 'return 2;']],
            ])]]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ], 200),
        'https://api.github.com/repos/acme/widgets/pulls/7/reviews' => Http::response(['id' => 777], 201),
    ]);

    (new ReviewPullRequestJob($pr->id))->handle(
        app(AiReviewService::class),
        app(ReviewPublisher::class),
    );

    $body = sentReviewBody('POST', '/pulls/7/reviews');

    expect($body)->toContain('| ⏱️ Estimated effort | 🔵⚪⚪⚪⚪ (1/5) |')
        ->toContain('| 🎯 Score | 91/100 |')
        ->toContain('**🔑 Key issues to review**')
        ->and(substr_count($body, '```prompt'))->toBe(1)
        ->and($pr->fresh()->github_review_id)->toBe('777')
        ->and(ReviewComment::count())->toBe(1);
});

it('polls only new non-draft shas', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['full_name' => 'acme/widgets']);
    PullRequest::factory()->create([
        'repository_id' => $repository->id,
        'number' => 1,
        'head_sha' => 'sha1',
        'last_reviewed_sha' => 'sha1',
        'review_status' => 'reviewed',
        'is_draft' => false,
    ]);

    Http::fake([
        'https://api.github.com/repos/*' => Http::response([
            ['number' => 1, 'head' => ['sha' => 'sha1'], 'state' => 'open', 'draft' => false],
            ['number' => 2, 'head' => ['sha' => 'sha2'], 'state' => 'open', 'draft' => true],
            ['number' => 3, 'head' => ['sha' => 'sha3'], 'state' => 'open', 'draft' => false],
        ], 200, ['ETag' => 'W/"x"']),
    ]);

    (new PollRepositoryJob($repository->id))->handle();

    Queue::assertPushed(ReviewPullRequestJob::class, 1);
});
