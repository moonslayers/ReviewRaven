<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class DemoSmellsV3
{
    private const CUSTOMER_COLUMNS = ['id', 'name', 'email'];

    private const ALLOWED_SORTS = ['id', 'name', 'created_at'];

    private const ALLOWED_PROFILE_FIELDS = ['name', 'email', 'phone'];

    public function searchCustomers(string $term, string $sort): array
    {
        $column = in_array($sort, self::ALLOWED_SORTS, true) ? $sort : 'name';
        $escapedTerm = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);

        return DB::table('customers')
            ->select(self::CUSTOMER_COLUMNS)
            ->where('name', 'like', '%'.$escapedTerm.'%')
            ->orderBy($column)
            ->get()
            ->all();
    }

    public function notifyAll(): void
    {
        DB::transaction(function (): void {
            DB::table('customers')->chunkById(500, function ($customers): void {
                $rows = $customers->map(fn ($customer): array => [
                    'customer_id' => $customer->id,
                    'sent_at' => now(),
                ])->all();

                if ($rows !== []) {
                    DB::table('notifications')->insert($rows);
                }
            });
        });
    }

    public function runReport(string $file): string
    {
        $basePath = realpath(storage_path('reports'));
        $path = realpath($file);

        if ($basePath === false || $path === false || ! str_starts_with($path, $basePath.DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('Invalid report path.');
        }

        return File::get($path);
    }

    public function importProfile(array $data, int $id): void
    {
        $validated = Validator::make($data, [
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255'],
            'phone' => ['sometimes', 'string', 'max:32'],
        ])->validate();

        $attributes = array_intersect_key($validated, array_flip(self::ALLOWED_PROFILE_FIELDS));

        if ($attributes === [] || ! DB::table('customers')->where('id', $id)->exists()) {
            return;
        }

        DB::table('customers')->where('id', $id)->update($attributes);
    }
}
