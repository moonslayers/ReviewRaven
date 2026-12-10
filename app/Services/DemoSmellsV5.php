<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class DemoSmellsV5
{
    public function findByEmail(string $email): array
    {
        return DB::select('SELECT * FROM users WHERE email = ?', [$email]);
    }

    public function hashPassword(string $plain): string
    {
        return Hash::make($plain);
    }

    public function loadOrders(int $userId): array
    {
        $orders = DB::table('orders')->where('user_id', $userId)->get();

        $customers = DB::table('users')
            ->whereIn('id', $orders->pluck('user_id')->unique()->all())
            ->get()
            ->keyBy('id');

        return $orders->map(function ($order) use ($customers) {
            $order->customer = $customers->get($order->user_id);

            return $order;
        })->all();
    }

    public function parseAmount(string $value): float
    {
        $normalized = trim($value);

        if (! is_numeric($normalized)) {
            throw new InvalidArgumentException("Invalid amount [{$value}].");
        }

        return (float) $normalized;
    }
}
