<?php

namespace App\Services\GitHub;

use Illuminate\Support\Facades\Http;

class GitHubFileService
{
    private GitHubClient $client;

    public function __construct(private string $token)
    {
        $this->client = new GitHubClient($token);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listChangedFiles(string $owner, string $repo, int $number): array
    {
        $files = [];
        $page = 1;
        do {
            $response = Http::withToken($this->token)
                ->timeout(30)->retry(2, 200)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get($this->client->baseUrl()."/repos/{$owner}/{$repo}/pulls/{$number}/files", [
                    'per_page' => 100,
                    'page' => $page,
                ]);
            $response->throw();
            $batch = $response->json() ?: [];
            array_push($files, ...$batch);
            $page++;
        } while (count($batch) === 100);

        return $files;
    }

    public function getPullRequestDiff(string $owner, string $repo, int $number): string
    {
        $response = Http::withToken($this->token)
            ->timeout(30)->retry(2, 200)
            ->withHeaders(['Accept' => 'application/vnd.github.v3.diff'])
            ->get($this->client->baseUrl()."/repos/{$owner}/{$repo}/pulls/{$number}");

        $response->throw();

        return (string) $response->body();
    }

    /**
     * Diff between two refs through the compare API. Returns null when GitHub
     * cannot resolve the range (404), so callers can fall back to the full PR diff.
     */
    public function getCompareDiff(string $owner, string $repo, string $base, string $head): ?string
    {
        $response = Http::withToken($this->token)
            ->timeout(30)->retry(2, 200, throw: false)
            ->withHeaders(['Accept' => 'application/vnd.github.v3.diff'])
            ->get($this->client->baseUrl()."/repos/{$owner}/{$repo}/compare/{$base}...{$head}");

        if ($response->status() === 404) {
            return null;
        }

        $response->throw();

        return (string) $response->body();
    }

    public function getFilePatch(string $owner, string $repo, int $number, string $path): ?string
    {
        foreach ($this->listChangedFiles($owner, $repo, $number) as $file) {
            if (($file['filename'] ?? null) === $path) {
                return $file['patch'] ?? null;
            }
        }

        return null;
    }

    public function readFileFromBranch(string $owner, string $repo, string $path, string $ref, int $offset = 1, int $limit = 2000): string
    {
        $limit = min($limit, (int) config('reviewraven.file_read_max_lines', 2000));

        $meta = Http::withToken($this->token)
            ->timeout(30)->retry(2, 200, throw: false)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get($this->client->baseUrl()."/repos/{$owner}/{$repo}/contents/{$path}", ['ref' => $ref]);

        if ($meta->failed()) {
            return "Unable to read {$path}: HTTP {$meta->status()}";
        }

        $data = $meta->json();
        $size = (int) ($data['size'] ?? 0);

        if ($size > 1024 * 1024) {
            $sha = $data['sha'] ?? null;
            if ($sha) {
                $blob = Http::withToken($this->token)
                    ->timeout(30)->retry(2, 200, throw: false)
                    ->withHeaders(['Accept' => 'application/vnd.github+json'])
                    ->get($this->client->baseUrl()."/repos/{$owner}/{$repo}/git/blobs/{$sha}");
                if ($blob->successful()) {
                    $content = base64_decode(str_replace("\n", '', $blob->json('content') ?? ''), true);
                } else {
                    return "Unable to read {$path}: blob fetch failed";
                }
            } else {
                return "Unable to read {$path}: missing blob sha";
            }
        } else {
            $content = base64_decode(str_replace("\n", '', $data['content'] ?? ''), true);
        }

        if ($content === false) {
            return "Unable to decode {$path}";
        }

        if (str_contains($content, "\0")) {
            return "Binary file: {$path}";
        }

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $offset = max(1, $offset);
        $slice = array_slice($lines, $offset - 1, $limit);

        return implode("\n", $slice);
    }
}
