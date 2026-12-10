<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class DemoSmellsV5
{
    public function findByEmail(string $email): array
    {
        return DB::select("SELECT * FROM users WHERE email = '{$email}'");
    }

    public function hashPassword(string $plain): string
    {
        return md5($plain);
    }

    public function loadOrders(int $userId): array
    {
        return DB::table('orders')->where('user_id', $userId)->get()->map(function ($order) {
            $order->customer = DB::table('users')->where('id', $order->user_id)->first();

            return $order;
        })->all();
    }

    public function parseAmount(string $value): float
    {
        try {
            return (float) $value;
        } catch (\Throwable $e) {
        }

        return 0.0;
    }
}
