<?php

namespace App\Services\GitHub;

use Illuminate\Support\Facades\Http;

class GitHubCommentService
{
    private GitHubClient $client;

    public function __construct(private string $token)
    {
        $this->client = new GitHubClient($token);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listIssueComments(string $owner, string $repo, int $number, ?string $since = null, int $sinceId = 0): array
    {
        $comments = [];
        $page = 1;
        do {
            $query = ['per_page' => 100, 'page' => $page, 'sort' => 'created', 'direction' => 'asc'];
            if ($since !== null) {
                $query['since'] = $since;
            }
            $response = Http::withToken($this->token)
                ->timeout(30)->retry(2, 200)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get($this->client->baseUrl()."/repos/{$owner}/{$repo}/issues/{$number}/comments", $query);
            $response->throw();
            $batch = $response->json() ?: [];
            foreach ($batch as $comment) {
                if ((int) ($comment['id'] ?? 0) > $sinceId) {
                    $comments[] = $comment;
                }
            }
            $page++;
        } while (count($batch) === 100);

        return $comments;
    }

    /**
     * @return array<string, mixed>
     */
    public function publishReply(string $owner, string $repo, int $number, string $body): array
    {
        if (mb_strlen($body) > (int) config('reviewraven.truncation_max_body_chars', 60000)) {
            $body = mb_substr($body, 0, (int) config('reviewraven.truncation_max_body_chars', 60000))."\n\n… (truncated)";
        }
        $response = Http::withToken($this->token)
            ->timeout(30)->retry(2, 200)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post($this->client->baseUrl()."/repos/{$owner}/{$repo}/issues/{$number}/comments", [
                'body' => $body,
            ]);
        $response->throw();

        return $response->json() ?: [];
    }

    /**
     * @return string|null permission level (read|write|maintain|admin) or null on failure
     */
    public function collaboratorPermission(string $owner, string $repo, string $username): ?string
    {
        try {
            $response = Http::withToken($this->token)
                ->timeout(10)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get($this->client->baseUrl()."/repos/{$owner}/{$repo}/collaborators/{$username}/permission");
            if (! $response->successful()) {
                return null;
            }

            return (string) ($response->json('permission') ?? '');
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function addEyesReaction(string $owner, string $repo, int|string $commentId): void
    {
        try {
            Http::withToken($this->token)
                ->timeout(10)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->post($this->client->baseUrl()."/repos/{$owner}/{$repo}/issues/comments/{$commentId}/reactions", [
                    'content' => 'eyes',
                ]);
        } catch (\Throwable $e) {
            // best-effort
        }
    }
}
