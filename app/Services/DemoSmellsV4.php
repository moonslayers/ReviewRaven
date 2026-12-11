<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class DemoSmellsV4
{
    public function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];

        return implode('', array_map(fn (string $part): string => mb_substr($part, 0, 1), $parts));
    }

    /**
     * @return array<int, \stdClass>
     */
    public function findUser(string $email): array
    {
        return DB::select('SELECT * FROM users WHERE email = ?', [$email]);
    }

    public function refund(int $orderId, float $amount): float
    {
        $amountCents = (int) round($amount * 100);

        if ($amountCents <= 0) {
            throw new \InvalidArgumentException('Refund amount must be positive.');
        }

        return DB::transaction(function () use ($orderId, $amountCents): float {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();

            if ($order === null) {
                throw new \InvalidArgumentException("Order {$orderId} not found.");
            }

            $totalCents = (int) round((float) $order->total * 100);
            $newTotalCents = $totalCents - $amountCents;

            if ($newTotalCents < 0) {
                throw new \InvalidArgumentException("Refund exceeds the total of order {$orderId}.");
            }

            $newTotal = $newTotalCents / 100;

            $affected = DB::table('orders')
                ->where('id', $orderId)
                ->where('total', '>=', $amountCents / 100)
                ->update(['total' => $newTotal]);

            if ($affected === 0) {
                throw new \RuntimeException("Concurrent refund detected for order {$orderId}.");
            }

            return $newTotal;
        });
    }
}
