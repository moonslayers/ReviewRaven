<?php

namespace App\Services\GitHub;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class GitHubClient
{
    public function __construct(private ?string $token = null) {}

    public function baseUrl(): string
    {
        return (string) config('services.github.base_url');
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl(), '/').'/'.ltrim($path, '/');
    }

    public function apiVersion(): string
    {
        return (string) config('services.github.api_version');
    }

    public function timeout(): int
    {
        return (int) config('reviewraven.http_timeout', 20);
    }

    public function retries(): int
    {
        return (int) config('reviewraven.http_retries', 2);
    }

    public function retryDelay(): int
    {
        return (int) config('reviewraven.http_retry_delay_ms', 200);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function request(array $headers = []): PendingRequest
    {
        $request = Http::withHeaders(array_merge([
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => $this->apiVersion(),
        ], $headers));

        if ($this->token !== null && $this->token !== '') {
            $request = $request->withToken($this->token);
        }

        return $request
            ->timeout($this->timeout())
            ->retry($this->retries(), $this->retryDelay(), throw: false);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, array<string, mixed>>
     */
    public function paginate(string $path, array $query = [], int $perPage = 100): array
    {
        $items = [];
        $page = 1;
        do {
            $response = $this->request()->get($this->url($path), array_merge($query, [
                'per_page' => $perPage,
                'page' => $page,
            ]));
            $response->throw();
            $batch = $response->json() ?: [];
            if (! is_array($batch)) {
                break;
            }
            array_push($items, ...$batch);
            $page++;
        } while (count($batch) === $perPage);

        return $items;
    }
}
