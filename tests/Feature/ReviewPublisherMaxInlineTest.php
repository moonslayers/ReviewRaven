<?php

use App\Models\PullRequest;
use App\Models\ReviewComment;
use App\Services\ReviewPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('publishes all findings in the main review regardless of max_inline', function () {
    Http::fake(['*' => Http::response(['id' => 1], 201)]);
    $pr = PullRequest::factory()->create();
    $findings = [];
    for ($i = 0; $i < 30; $i++) {
        $sev = $i % 3 === 0 ? 'error' : ($i % 3 === 1 ? 'warning' : 'info');
        $findings[] = ['path' => 'foo.php', 'line' => 1, 'severity' => $sev, 'body' => "finding $i"];
    }

    app(ReviewPublisher::class)->publish($pr, 'ghp_test', 'summary', $findings, 'COMMENT', 10);

    Http::assertSent(function (Request $request): bool {
        $body = (string) ($request['body'] ?? '');

        for ($i = 0; $i < 30; $i++) {
            if (! str_contains($body, "finding {$i}")) {
                return false;
            }
        }

        return $request->method() === 'POST'
            && str_ends_with($request->url(), '/reviews')
            && ($request['comments'] ?? null) === []
            && substr_count($body, '<summary>📁 foo.php') === 1
            && substr_count($body, '```prompt') === 1;
    });

    expect($pr->fresh()->review_version)->toBe(1)
        ->and(ReviewComment::count())->toBe(30);
});

it('publishes no inline comments when max_inline is 0', function () {
    Http::fake(['*' => Http::response(['id' => 2], 201)]);
    $pr = PullRequest::factory()->create();

    app(ReviewPublisher::class)->publish(
        $pr,
        'ghp_test',
        'summary',
        [['path' => 'foo.php', 'line' => 1, 'severity' => 'error', 'body' => 'x']],
        'COMMENT',
        0,
    );

    Http::assertSent(fn (Request $request) => ($request['comments'] ?? null) === []
        && str_contains((string) ($request['body'] ?? ''), '<details>'));
    expect(ReviewComment::count())->toBe(1);
});
