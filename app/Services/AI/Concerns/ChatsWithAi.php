<?php

namespace App\Services\AI\Concerns;

use App\Models\AiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

trait ChatsWithAi
{
    public function isContextOverflow(\Throwable $e): bool
    {
        return self::isContextOverflowError($e);
    }

    public static function isContextOverflowError(\Throwable $e): bool
    {
        $status = null;
        if (method_exists($e, 'response') && $e->response() !== null) {
            $status = $e->response()->status();
        } elseif (property_exists($e, 'status')) {
            $status = $e->status;
        }
        if (in_array($status, [413], true)) {
            return true;
        }

        $text = strtolower($e->getMessage().' '.(method_exists($e, 'response') && $e->response() !== null ? (string) $e->response()->body() : ''));
        $needles = [
            'context length', 'context window', 'context overflow', 'context size',
            'too many tokens', 'too many input tokens', 'input too long', 'input too large',
            'prompt is too long', 'prompt too long', 'max tokens', 'maximum tokens',
            'token limit', 'exceeds the context', 'exceeds context', 'request too large',
            'content too large', 'payload too large',
        ];
        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                if (str_contains($text, 'rate limit') || str_contains($text, 'too many requests')) {
                    continue;
                }

                return true;
            }
        }

        if (in_array($status, [400, 422], true) && (str_contains($text, 'token') || str_contains($text, 'context') || str_contains($text, 'length') || str_contains($text, 'long'))) {
            return true;
        }

        return false;
    }

    public function isContextLimitError(\Throwable $e): bool
    {
        return self::isContextOverflowError($e);
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<string, array<string, mixed>>  $tools
     * @return array<string, mixed>
     */
    protected function chat(AiProvider $provider, array $messages, array $tools, ?\DateTimeInterface $deadline = null): array
    {
        $base = rtrim($provider->base_url, '/');
        $headers = array_merge(['Content-Type' => 'application/json'], $provider->extra_headers ?? []);
        $timeout = $this->timeoutFor($deadline);
        $retries = (int) config('reviewraven.http_retries', 2);
        $retryDelay = (int) config('reviewraven.http_retry_delay_ms', 200);

        $type = $provider->type->value;

        if ($type === 'anthropic_compatible') {
            $anthropicTools = [];
            foreach ($tools as $tool) {
                $anthropicTools[] = [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'input_schema' => $tool['parameters'],
                ];
            }
            $payload = [
                'model' => $provider->model,
                'max_tokens' => (int) config('reviewraven.ai_max_tokens', 4096),
                'system' => collect($messages)->firstWhere('role', 'system')['content'] ?? '',
                'messages' => array_values(array_filter($messages, fn ($m) => $m['role'] !== 'system')),
            ];
            if ($anthropicTools !== []) {
                $payload['tools'] = $anthropicTools;
            }
            $response = Http::withToken($provider->api_key)
                ->retry($retries, $retryDelay, fn (\Throwable $e): bool => $this->shouldRetry($e))
                ->timeout($timeout)
                ->withHeaders(array_merge($headers, ['anthropic-version' => '2023-06-01']))
                ->post("{$base}/messages", $payload);
            $response->throw();

            $data = $response->json();

            return is_array($data) ? $data : [];
        }

        $openaiTools = [];
        foreach ($tools as $tool) {
            $openaiTools[] = ['type' => 'function', 'function' => $tool];
        }

        $payload = [
            'model' => $provider->model,
            'messages' => $messages,
            'max_tokens' => (int) config('reviewraven.ai_max_tokens', 4096),
            'response_format' => ['type' => 'json_object'],
        ];
        if ($openaiTools !== []) {
            $payload['tools'] = $openaiTools;
            $payload['tool_choice'] = 'auto';
        }

        $response = Http::withToken($provider->api_key)
            ->retry($retries, $retryDelay, fn (\Throwable $e): bool => $this->shouldRetry($e))
            ->timeout($timeout)
            ->withHeaders($headers)
            ->post("{$base}/chat/completions", $payload);
        $response->throw();

        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    /**
     * Retry only transient failures: connection errors, rate limits and 5xx.
     * Context-overflow responses (413, or 400/422 with context wording) are
     * deterministic, so retrying them only burns the deadline.
     */
    private function shouldRetry(\Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        $status = null;
        if ($e instanceof RequestException && $e->response !== null) {
            $status = $e->response->status();
        } elseif (method_exists($e, 'response') && $e->response() !== null) {
            $status = $e->response()->status();
        }

        if ($status === 429) {
            return true;
        }

        return $status !== null && $status >= 500;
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
