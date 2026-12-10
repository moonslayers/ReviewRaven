<?php

use App\Models\GithubConnection;
use App\Services\GitHub\GithubConnectionService;
use Illuminate\Support\Facades\Http;

it('validates token and returns scopes array', function () {
    Http::fake([
        'https://api.github.com/user' => Http::response(['login' => 'octocat'], 200, ['X-OAuth-Scopes' => 'repo, read:org']),
    ]);

    $result = app(GithubConnectionService::class)->validateToken('ghp_test');

    expect($result['login'])->toBe('octocat');
    expect($result['scopes'])->toBe(['repo', 'read:org']);
});

it('persists and reloads scopes as array cast', function () {
    $conn = GithubConnection::factory()->create(['scopes' => ['repo', 'read:org']]);

    $fresh = GithubConnection::find($conn->id);

    expect($fresh->scopes)->toBeArray();
    expect(implode(',', $fresh->scopes))->toBe('repo,read:org');
});
