<?php

use App\Enums\ReviewCommentStatus;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewComment;
use App\Services\AI\AiReviewService;
use App\Services\AI\ReviewRavenPrompt;
use App\Services\GitHub\GitHubFileService;
use App\Services\ReviewPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function fakeContextGithub(): void
{
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/reviews/') && $request->method() === 'PUT') {
            return Http::response(['id' => 555], 200);
        }
        if (str_ends_with($request->url(), '/reviews') && $request->method() === 'POST') {
            return Http::response(['id' => 555], 201);
        }

        return Http::response([], 200);
    });
}

function contextPullRequest(string $headSha = 'newsha'): PullRequest
{
    $repository = Repository::factory()->create(['full_name' => 'acme/widgets', 'default_branch' => 'main']);

    return PullRequest::factory()->create([
        'repository_id' => $repository->id,
        'number' => 1,
        'head_sha' => $headSha,
        'last_reviewed_sha' => 'oldsha',
        'review_status' => 'pending',
    ]);
}

function contextReviewBody(string $method, string $urlFragment): string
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

/**
 * @return array<string, mixed>
 */
function contextFinding(int $line, string $path = 'app/Services/DemoSmellsV4.php'): array
{
    return [
        'path' => $path,
        'line' => $line,
        'severity' => 'info',
        'type' => 'minor',
        'body' => "Unrelated demo service ships in app/Services.\n\nDetails.",
    ];
}

it('updates the line and keeps one row when the same cause moves', function () {
    fakeContextGithub();
    $pr = contextPullRequest();

    app(ReviewPublisher::class)->publishInitial($pr, 'ghp_test', 'summary', [contextFinding(14)], 'COMMENT', 10);
    $original = ReviewComment::firstOrFail();
    $cause = $original->cause_hash;

    app(ReviewPublisher::class)->publishUpdate($pr, 'ghp_test', 'summary', [contextFinding(40)], 'COMMENT', 10);

    expect(ReviewComment::count())->toBe(1)
        ->and($original->fresh()->line)->toBe(40)
        ->and($original->fresh()->cause_hash)->toBe($cause)
        ->and($original->fresh()->status)->toBe(ReviewCommentStatus::Active);

    $body = contextReviewBody('PUT', '/reviews/555');
    expect($body)->toContain('♻️ Persistentes: `app/Services/DemoSmellsV4.php:40`')
        ->not->toContain('🆕 Nuevos: `app/Services/DemoSmellsV4.php:40`');
});

it('does not re-report the same cause from another file', function () {
    fakeContextGithub();
    $pr = contextPullRequest();

    app(ReviewPublisher::class)->publishInitial($pr, 'ghp_test', 'summary', [contextFinding(10, 'src/a.php')], 'COMMENT', 10);
    $original = ReviewComment::firstOrFail();

    app(ReviewPublisher::class)->publishUpdate($pr, 'ghp_test', 'summary', [contextFinding(20, 'src/b.php')], 'COMMENT', 10);

    expect(ReviewComment::count())->toBe(1)
        ->and($original->fresh()->path)->toBe('src/b.php')
        ->and($original->fresh()->line)->toBe(20);

    $body = contextReviewBody('PUT', '/reviews/555');
    expect($body)->toContain('♻️ Persistentes: `src/b.php:20`')
        ->not->toContain('🆕 Nuevos: `src/b.php:20`');
});

it('never reopens a resolved cause', function () {
    fakeContextGithub();
    $pr = contextPullRequest();

    app(ReviewPublisher::class)->publishInitial($pr, 'ghp_test', 'summary', [contextFinding(14)], 'COMMENT', 10);
    app(ReviewPublisher::class)->publishUpdate($pr, 'ghp_test', 'summary', [], 'COMMENT', 10);

    $resolved = ReviewComment::firstOrFail();
    expect($resolved->status)->toBe(ReviewCommentStatus::Resolved);

    app(ReviewPublisher::class)->publishUpdate($pr, 'ghp_test', 'summary', [contextFinding(40)], 'COMMENT', 10);

    expect(ReviewComment::count())->toBe(1)
        ->and($resolved->fresh()->status)->toBe(ReviewCommentStatus::Resolved);
});

it('falls back to path and body hash for legacy comments without a cause', function () {
    fakeContextGithub();
    $pr = contextPullRequest();
    $pr->update(['github_review_id' => '555', 'review_version' => 1]);

    $legacy = ReviewComment::factory()->create([
        'pull_request_id' => $pr->id,
        'review_run_id' => null,
        'path' => 'src/old.php',
        'line' => 1,
        'cause_hash' => null,
        'title' => null,
        'body_hash' => hash('sha256', "Unrelated demo service ships in app/Services.\n\nDetails."),
        'commit_sha' => 'oldsha',
        'status' => 'active',
    ]);

    app(ReviewPublisher::class)->publishUpdate($pr, 'ghp_test', 'summary', [contextFinding(5, 'src/new.php')], 'COMMENT', 10);

    expect(ReviewComment::count())->toBe(1)
        ->and($legacy->fresh()->path)->toBe('src/new.php')
        ->and($legacy->fresh()->line)->toBe(5)
        ->and($legacy->fresh()->cause_hash)->not->toBeNull();
});

it('falls back to the full pull request diff when the compare range is missing', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/*' => Http::response('', 404),
        'https://api.github.com/repos/acme/widgets/pulls/1' => Http::response("diff --git a/src/Foo.php b/src/Foo.php\n+return 1;\n", 200),
    ]);

    $pr = contextPullRequest();
    $context = app(AiReviewService::class)->buildContext($pr, new GitHubFileService('ghp_test'));

    expect($context->fullDiff)->toContain('diff --git a/src/Foo.php')
        ->and($context->incrementalDiff)->toBe('')
        ->and($context->hasIncremental)->toBeFalse();
});

it('builds full and incremental diffs from the compare api when available', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/acme/widgets/compare/main...newsha' => Http::response("FULL DIFF\n", 200),
        'https://api.github.com/repos/acme/widgets/compare/oldsha...newsha' => Http::response("INCREMENTAL DIFF\n", 200),
    ]);

    $pr = contextPullRequest();
    $context = app(AiReviewService::class)->buildContext($pr, new GitHubFileService('ghp_test'));

    expect($context->fullDiff)->toContain('FULL DIFF')
        ->and($context->incrementalDiff)->toContain('INCREMENTAL DIFF')
        ->and($context->hasIncremental)->toBeTrue();
});

it('tells the model to keep previous causes instead of re-reporting them', function () {
    expect(ReviewRavenPrompt::PROMPT)
        ->toContain('PREVIOUS FINDINGS')
        ->toContain('reusing its previous title verbatim')
        ->toContain('never reopen a resolved one');
});
