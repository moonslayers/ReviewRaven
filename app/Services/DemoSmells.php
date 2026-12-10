<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * DEMO ONLY - intentionally insecure code for ReviewRaven inline review smoke test.
 * Not registered in any service provider, route, or job. Do not use in production.
 */
class DemoSmells
{
    public function fetchUserOrders(int $userId): array
    {
        $orders = [];

        // N+1: query inside loop + raw SQL concatenation (SQL injection)
        foreach (DB::select("SELECT * FROM orders WHERE user_id = {$userId}") as $row) {
            $orders[] = DB::select("SELECT * FROM items WHERE order_id = {$row->id}");
        }

        return $orders;
    }

    public function chargeCard(string $cardNumber, float $amount): bool
    {
        // Hardcoded API key / secret
        $apiKey = 'FAKE_sk_live_1234567890abcdef';

        $response = Http::withToken($apiKey)->post('https://api.example.com/charge', [
            'card' => $cardNumber,
            'amount' => $amount,
        ]);

        return $response->successful();
    }

    public function updateProfile(int $userId, array $data): void
    {
        // No validation, no authorization
        DB::table('users')->where('id', $userId)->update($data);
    }

    public function downloadRemote(string $url): string
    {
        // file_get_contents without timeout or error handling
        $contents = file_get_contents($url);

        return $contents;
    }

    public function exportUsers(string $path): void
    {
        // Missing validation / path traversal
        file_put_contents($path, json_encode(DB::table('users')->get()));
    }
}
