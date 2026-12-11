<?php

namespace App\Services\GitHub;

use App\Models\GithubConnection;
use App\Models\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;

class GithubConnectionService
{
    private GitHubClient $client;

    public function __construct()
    {
        $this->client = new GitHubClient;
    }

    /**
     * @return array{login: mixed, scopes: array<int, string>}
     */
    public function validateToken(string $token): array
    {
        $response = Http::withToken($token)
            ->timeout(15)
            ->retry(2, 200)
            ->get($this->client->baseUrl().'/user');

        $response->throw();

        $scopes = $response->header('X-OAuth-Scopes');

        return [
            'login' => $response->json('login'),
            'scopes' => array_values(array_filter(array_map('trim', explode(',', (string) $scopes)))),
        ];
    }

    public function importRepositories(GithubConnection $connection): int
    {
        $response = Http::withToken($connection->token)
            ->timeout(30)
            ->retry(2, 200)
            ->get($this->client->baseUrl().'/user/repos', [
                'per_page' => 100,
                'sort' => 'updated',
            ]);

        $response->throw();

        $rows = [];
        foreach ($response->json() as $repo) {
            $rows[] = [
                'github_connection_id' => $connection->id,
                'full_name' => $repo['full_name'],
                'default_branch' => $repo['default_branch'] ?? 'main',
                'is_active' => false,
                'poll_interval_minutes' => 1,
                'updated_at' => now(),
                'created_at' => now(),
            ];
        }

        if ($rows !== []) {
            try {
                Repository::upsert(
                    $rows,
                    ['github_connection_id', 'full_name'],
                    ['default_branch', 'updated_at']
                );
            } catch (QueryException $e) {
                foreach ($rows as $row) {
                    Repository::updateOrCreate(
                        [
                            'github_connection_id' => $row['github_connection_id'],
                            'full_name' => $row['full_name'],
                        ],
                        [
                            'default_branch' => $row['default_branch'],
                            'updated_at' => $row['updated_at'],
                        ]
                    );
                }
            }
        }

        return count($rows);
    }
}
