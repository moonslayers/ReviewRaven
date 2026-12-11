<?php

namespace App\Services\AI\Concerns;

use App\Models\AiProvider;
use Illuminate\Support\Facades\Http;

trait ChatsWithAi
{
    protected function chat(AiProvider $provider, array $messages, array $tools, ?\DateTimeInterface $deadline = null): array
    {
        $base = rtrim($provider->base_url, '/');
        $headers = array_merge(['Content-Type' => 'application/json'], $provider->extra_headers ?? []);
        $timeout = $this->timeoutFor($deadline);
        $retries = (int) config('reviewraven.http_retries', 2);
        $retryDelay = (int) config('reviewraven.http_retry_delay_ms', 200);

        $type = $provider->type instanceof \BackedEnum ? $provider->type->value : (string) $provider->type;

        if ($type === 'anthropic_compatible') {
            $anthropicTools = [];
            foreach ($tools as $tool) {
                $anthropicTools[] = [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'input_schema' => $tool['parameters'],
                ];
            }
            $response = Http::withToken($provider->api_key)
                ->retry($retries, $retryDelay)
                ->timeout($timeout)
                ->withHeaders(array_merge($headers, ['anthropic-version' => '2023-06-01']))
                ->post("{$base}/messages", [
                    'model' => $provider->model,
                    'max_tokens' => (int) config('reviewraven.ai_max_tokens', 4096),
                    'system' => collect($messages)->firstWhere('role', 'system')['content'] ?? '',
                    'messages' => array_values(array_filter($messages, fn ($m) => $m['role'] !== 'system')),
                    'tools' => $anthropicTools,
                ]);
            $response->throw();

            $data = $response->json();

            return is_array($data) ? $data : [];
        }

        $openaiTools = [];
        foreach ($tools as $tool) {
            $openaiTools[] = ['type' => 'function', 'function' => $tool];
        }

        $response = Http::withToken($provider->api_key)
            ->retry($retries, $retryDelay)
            ->timeout($timeout)
            ->withHeaders($headers)
            ->post("{$base}/chat/completions", [
                'model' => $provider->model,
                'messages' => $messages,
                'tools' => $openaiTools,
                'tool_choice' => 'auto',
            ]);
        $response->throw();

        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    protected function timeoutFor(?\DateTimeInterface $deadline): int
    {
        if ($deadline === null) {
            return 60;
        }
        $remaining = $deadline->getTimestamp() - now()->getTimestamp();
        if ($remaining <= 0) {
            throw new \RuntimeException('AI deadline exceeded');
        }

        return max(1, min((int) config('reviewraven.ai_call_timeout', 300), $remaining));
    }
}
