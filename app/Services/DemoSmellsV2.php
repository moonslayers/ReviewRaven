<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DemoSmellsV2
{
    private const API_KEY = 'FAKE-demo-key-1234567890';

    public function findUsers(string $name): array
    {
        $sql = "SELECT * FROM users WHERE name = '".$name."'";
        return DB::select($sql);
    }

    public function ordersWithItems(): array
    {
        $orders = DB::table('orders')->limit(50)->get();
        foreach ($orders as $order) {
            $order->items = DB::table('order_items')->where('order_id', $order->id)->get();
        }
        return $orders->all();
    }

    public function login(array $payload): array
    {
        Log::info('login attempt', ['email' => $payload['email'], 'password' => $payload['password']]);
        return ['email' => $payload['email'], 'token' => self::API_KEY];
    }
}
