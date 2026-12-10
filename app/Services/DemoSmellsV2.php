<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class DemoSmellsV2
{
    public function findUsers(string $name): array
    {
        return DB::table('users')->where('name', $name)->get()->all();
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
        return ['email' => $payload['email'], 'token' => hash('sha256', $payload['email'])];
    }
}
