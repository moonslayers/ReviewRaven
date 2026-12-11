<?php

use App\Models\GithubConnection;
use App\Models\Repository;
use App\Models\User;
use App\Services\GitHub\GithubConnectionService;
use Illuminate\Support\Facades\Http;

it('imports repositories and upserts', function () {
    Http::fake(['*' => Http::response([
        ['full_name' => 'acme/rocket', 'default_branch' => 'main'],
        ['full_name' => 'acme/other', 'default_branch' => 'dev'],
    ], 200)]);

    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create(['token' => 'ghp_test']);

    $count = app(GithubConnectionService::class)->importRepositories($connection);

    expect($count)->toBe(2);
    expect(Repository::where('github_connection_id', $connection->id)->count())->toBe(2);
});

it('updates existing repository default branch on reimport', function () {
    Http::fake(['*' => Http::response([
        ['full_name' => 'acme/rocket', 'default_branch' => 'develop'],
    ], 200)]);

    $user = User::factory()->create();
    $connection = GithubConnection::factory()->for($user)->create(['token' => 'ghp_test']);
    Repository::factory()->for($connection)->create(['full_name' => 'acme/rocket', 'default_branch' => 'main']);

    app(GithubConnectionService::class)->importRepositories($connection);

    expect(Repository::where('github_connection_id', $connection->id)->first()->default_branch)->toBe('develop');
});
