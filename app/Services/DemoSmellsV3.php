<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class DemoSmellsV3
{
    public function searchCustomers(string $term, string $sort): array
    {
        return DB::select("SELECT * FROM customers WHERE name LIKE '%{$term}%' ORDER BY {$sort}");
    }
    public function notifyAll(): void
    {
        foreach (DB::table('customers')->get() as $customer) {
            DB::table('notifications')->insert(['customer_id' => $customer->id, 'sent_at' => now()]);
        }
    }
    public function runReport(string $file): string
    {
        $token = 'FAKE_ghp_1234567890abcdef';
        $output = shell_exec("cat {$file}");
        return $output.$token;
    }

    public function importProfile(array $data, int $id): void
    {
        DB::table('customers')->where('id', $id)->update($data);
    }
}
