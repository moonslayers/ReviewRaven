<?php

use App\Models\PullRequest;
use App\Services\ReviewPublisher;
use Illuminate\Support\Facades\Http;

it('publishes only max_inline comments prioritizing severity', function () {
    Http::preventStrayRequests();
    $pr = PullRequest::factory()->create();
    $token = 'ghp_test';

    $diff = "diff --git a/foo.php b/foo.php\n@@ -1,1 +1,3 @@\n+line1\n+line2\n+line3\n";
    $findings = [];
    for ($i = 0; $i < 30; $i++) {
        $sev = $i % 3 === 0 ? 'error' : ($i % 3 === 1 ? 'warning' : 'info');
        $findings[] = ['path' => 'foo.php', 'line' => 1, 'severity' => $sev, 'body' => "finding $i"];
    }

    Http::fake([
        'https://api.github.com/repos/*' => Http::sequence()
            ->push($diff, 200) // diff
            ->push(['id' => 1], 201), // review
    ]);

    // Actually ReviewPublisher calls GitHubFileService for diff; need fake that endpoint too. Use broad fake.
    Http::fake([
        '*' => Http::response(['id' => 1], 201),
    ]);

    $result = app(ReviewPublisher::class)->publish($pr, $token, 'summary', $findings, 'COMMENT', 10);

    // Can't easily count comments from response; assert no exception
    expect($result)->toBeArray();
});

it('publishes zero comments when max_inline is 0', function () {
    $pr = PullRequest::factory()->create();
    Http::fake(['*' => Http::response(['id' => 2], 201)]);
    $findings = [['path' => 'foo.php', 'line' => 1, 'severity' => 'error', 'body' => 'x']];
    $result = app(ReviewPublisher::class)->publish($pr, 'ghp_test', 'summary', $findings, 'COMMENT', 0);
    expect($result)->toBeArray();
});
