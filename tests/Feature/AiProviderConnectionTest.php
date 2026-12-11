<?php

use App\Models\AiProvider;
use App\Services\AI\AiProviderService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

it('returns ok when HTTP succeeds', function () {
    Http::fake(['*' => Http::response(['data' => []], 200)]);
    $provider = AiProvider::factory()->create(['type' => 'openai_compatible']);

    $result = app(AiProviderService::class)->testConnection($provider);

    expect($result['ok'])->toBeTrue();
});

it('returns not ok on HTTP failure', function () {
    Http::fake(['*' => Http::response(['error' => 'bad'], 401)]);
    $provider = AiProvider::factory()->create(['type' => 'openai_compatible']);

    $result = app(AiProviderService::class)->testConnection($provider);

    expect($result['ok'])->toBeFalse();
});

it('handles anthropic compatible type via POST', function () {
    Http::fake(['*' => Http::response(['content' => []], 200)]);
    $provider = AiProvider::factory()->create(['type' => 'anthropic_compatible']);

    $result = app(AiProviderService::class)->testConnection($provider);

    expect($result['ok'])->toBeTrue();
});

it('returns not ok on connection exception', function () {
    Http::fake(function () {
        throw new ConnectionException('boom');
    });
    $provider = AiProvider::factory()->create();

    $result = app(AiProviderService::class)->testConnection($provider);

    expect($result['ok'])->toBeFalse();
});
