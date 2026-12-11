<?php

namespace App\Services\AI;

use App\Enums\AiProviderType;
use App\Models\AiProvider;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class AiProviderService
{
    /**
     * @return array{ok: bool, message: string}
     */
    public function testConnection(AiProvider $provider): array
    {
        $headers = ['Authorization' => 'Bearer '.$provider->api_key];
        foreach ($provider->extra_headers ?? [] as $k => $v) {
            $headers[$k] = $v;
        }

        $base = rtrim($provider->base_url, '/');

        try {
            if ($provider->type === AiProviderType::AnthropicCompatible) {
                $response = Http::withHeaders($headers)
                    ->timeout(10)
                    ->retry(2, 200, throw: false)
                    ->post($base.'/v1/messages', [
                        'model' => $provider->model,
                        'max_tokens' => 1,
                        'messages' => [['role' => 'user', 'content' => 'hi']],
                    ]);
            } else {
                $response = Http::withHeaders($headers)
                    ->timeout(10)
                    ->retry(2, 200, throw: false)
                    ->get($base.'/v1/models');
            }

            if ($response->successful()) {
                return ['ok' => true, 'message' => 'OK'];
            }

            return ['ok' => false, 'message' => 'HTTP '.$response->status().': '.$response->body()];
        } catch (ConnectionException $e) {
            return ['ok' => false, 'message' => 'Connection error: '.$e->getMessage()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return Collection<int, AiProvider>
     */
    public function orderedForUser(int $userId): Collection
    {
        return AiProvider::where('user_id', $userId)
            ->orderBy('priority')
            ->get();
    }
}
