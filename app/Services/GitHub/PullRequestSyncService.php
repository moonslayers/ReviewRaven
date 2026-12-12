<?php

namespace App\Services\GitHub;

use App\Models\PullRequest;
use App\Models\Repository;

class PullRequestSyncService
{
    /**
     * Return a persisted pull request, fetching and upserting it from GitHub
     * when the in-memory model no longer exists in the database (for example a
     * PR that never made it into a poll page, or a row removed mid-run).
     */
    public function ensure(PullRequest $pullRequest): ?PullRequest
    {
        if ($pullRequest->exists && PullRequest::query()->whereKey($pullRequest->getKey())->exists()) {
            return $pullRequest;
        }

        $repository = $pullRequest->repository;
        if (! $repository instanceof Repository) {
            return null;
        }

        $number = (int) $pullRequest->number;
        if ($number <= 0) {
            return null;
        }

        return $this->upsert($repository, $number);
    }

    /**
     * Fetch /repos/{owner}/{repo}/pulls/{number} and upsert the local row,
     * reusing the same columns the repository poll keeps in sync.
     */
    public function upsert(Repository $repository, int $number): ?PullRequest
    {
        $token = $repository->githubConnection?->token;
        if ($token === null || $token === '') {
            return null;
        }

        [$owner, $repo] = array_pad(explode('/', (string) $repository->full_name, 2), 2, '');
        if ($owner === '' || $repo === '') {
            return null;
        }

        $client = new GitHubClient($token);
        $response = $client->request()->get($client->url("/repos/{$owner}/{$repo}/pulls/{$number}"));

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();
        if (! is_array($data) || ! isset($data['number'])) {
            return null;
        }

        $number = (int) $data['number'];

        PullRequest::upsert(
            [[
                'repository_id' => $repository->id,
                'number' => $number,
                'head_sha' => $data['head']['sha'] ?? null,
                'state' => (string) ($data['state'] ?? 'open'),
                'is_draft' => (bool) ($data['draft'] ?? false),
                'last_seen_at' => now(),
                'updated_at' => now(),
                'created_at' => now(),
            ]],
            ['repository_id', 'number'],
            ['head_sha', 'state', 'is_draft', 'last_seen_at', 'updated_at']
        );

        return PullRequest::query()
            ->where('repository_id', $repository->id)
            ->where('number', $number)
            ->first();
    }
}
