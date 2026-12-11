<?php

namespace App\Services\Reviews;

use App\Services\GitHub\GitHubClient;
use Illuminate\Support\Facades\Http;

class GitHubReviewClient
{
    /**
     * @return array<string, mixed>
     */
    public function createReview(string $token, string $owner, string $repo, int $prNumber, string $body, string $event): array
    {
        $client = new GitHubClient($token);
        $review = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->timeout(30)
            ->retry(2, 200, throw: false)
            ->post($client->baseUrl()."/repos/{$owner}/{$repo}/pulls/{$prNumber}/reviews", [
                'body' => $body,
                'event' => $event,
                'comments' => [],
            ])->throw()->json();

        return is_array($review) ? $review : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateReview(string $token, string $owner, string $repo, int $prNumber, string $reviewId, string $body): array
    {
        $client = new GitHubClient($token);
        $review = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->timeout(30)
            ->retry(2, 200, throw: false)
            ->put($client->baseUrl()."/repos/{$owner}/{$repo}/pulls/{$prNumber}/reviews/{$reviewId}", [
                'body' => $body,
            ])->throw()->json();

        return is_array($review) ? $review : [];
    }
}
