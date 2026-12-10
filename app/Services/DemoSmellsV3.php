<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class DemoSmellsV3
{
    private const CUSTOMER_COLUMNS = ['id', 'name', 'email'];

    private const ALLOWED_SORTS = ['id', 'name', 'created_at'];

    private const ALLOWED_PROFILE_FIELDS = ['name', 'email', 'phone'];

    private const MAX_REPORT_BYTES = 5_242_880;

    public function searchCustomers(string $term, string $sort): array
    {
        if (! in_array($sort, self::ALLOWED_SORTS, true)) {
            throw new InvalidArgumentException('Unsupported sort column.');
        }

        $escapedTerm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);

        return DB::table('customers')
            ->select(self::CUSTOMER_COLUMNS)
            ->whereRaw("name LIKE ? ESCAPE '!'", ['%'.$escapedTerm.'%'])
            ->orderBy($sort)
            ->get()
            ->all();
    }

    public function notifyAll(): void
    {
        $sentAt = now();

        $pending = DB::table('customers')
            ->select('customers.id')
            ->selectRaw('? as sent_at', [$sentAt])
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('notifications')
                    ->whereColumn('notifications.customer_id', 'customers.id');
            });

        DB::table('notifications')->insertUsing(['customer_id', 'sent_at'], $pending);
    }

    public function runReport(string $file): string
    {
        $basePath = realpath(storage_path('reports'));
        $path = realpath($file);

        if ($basePath === false || $path === false || ! is_file($path) || ! str_starts_with($path, $basePath.DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('Invalid report path.');
        }

        $size = filesize($path);

        if ($size === false || $size > self::MAX_REPORT_BYTES) {
            throw new InvalidArgumentException('Report exceeds the maximum allowed size.');
        }

        return File::get($path);
    }

    public function importProfile(array $data, int $id): void
    {
        $validated = Validator::make($data, [
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('customers', 'email')->ignore($id)],
            'phone' => ['sometimes', 'string', 'regex:/^[0-9+\-\s()]{7,32}$/'],
        ])->validate();

        $attributes = array_intersect_key($validated, array_flip(self::ALLOWED_PROFILE_FIELDS));

        if ($attributes === []) {
            throw new InvalidArgumentException('No valid profile fields were provided.');
        }

        $attributes['updated_at'] = now();

        $updated = DB::table('customers')->where('id', $id)->update($attributes);

        if ($updated === 0) {
            throw new InvalidArgumentException('Customer not found or profile unchanged.');
        }
    }
}
