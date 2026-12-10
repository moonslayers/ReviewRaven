<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class DemoSmellsV4
{
    public function findUser(string $email): array
    {
        return DB::select('SELECT * FROM users WHERE email = ?', [$email]);
    }

    public function refund(int $orderId, float $amount): float
    {
        $order = DB::table('orders')->where('id', $orderId)->first();

        if ($order === null) {
            throw new \InvalidArgumentException("Order {$orderId} not found.");
        }

        $newTotal = $order->total - $amount;
        DB::table('orders')->where('id', $orderId)->update(['total' => $newTotal]);

        return $newTotal;
    }

    public function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];

        return implode('', array_map(fn (string $part): string => mb_substr($part, 0, 1), $parts));
    }
}
