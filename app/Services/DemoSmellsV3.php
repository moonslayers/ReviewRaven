<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DemoSmellsV3
{
    private const CUSTOMER_COLUMNS = ['id', 'name', 'email'];

    private const ALLOWED_SORTS = ['id', 'name', 'created_at'];

    private const ALLOWED_PROFILE_FIELDS = ['name', 'email', 'phone'];

    private const MAX_REPORT_BYTES = 5_242_880;

    private const MAX_SEARCH_RESULTS = 100;

    public function searchCustomers(string $term, string $sort): array
    {
        $term = trim($term);

        if ($term === '' || mb_strlen($term) > 100) {
            throw new InvalidArgumentException('Search term must be between 1 and 100 characters.');
        }

        if (! in_array($sort, self::ALLOWED_SORTS, true)) {
            throw new InvalidArgumentException('Unsupported sort column.');
        }

        $escapedTerm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);

        $query = DB::table('customers')
            ->select(self::CUSTOMER_COLUMNS)
            ->whereRaw("name LIKE ? ESCAPE '!'", [$escapedTerm.'%'])
            ->orderBy($sort);

        if ($sort !== 'id') {
            $query->orderBy('id');
        }

        return $query->limit(self::MAX_SEARCH_RESULTS)->get()->all();
    }

    public function notifyAll(): void
    {
        Cache::lock('demo:notify-all', 120)->block(10, function (): void {
            DB::transaction(function (): void {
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
            });
        });
    }

    public function runReport(string $file): string
    {
        $basePath = realpath(storage_path('reports'));

        if ($basePath === false) {
            throw new InvalidArgumentException('Reports directory is not available.');
        }

        $candidate = str_starts_with($file, DIRECTORY_SEPARATOR)
            ? $file
            : $basePath.DIRECTORY_SEPARATOR.$file;

        $path = realpath($candidate);

        if ($path === false || ! is_file($path) || ! str_starts_with($path, $basePath.DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('Invalid report path.');
        }

        try {
            $handle = fopen($path, 'rb');
        } catch (\Throwable) {
            $handle = false;
        }

        if ($handle === false) {
            throw new InvalidArgumentException('Unable to open the report.');
        }

        try {
            $contents = '';
            $remaining = self::MAX_REPORT_BYTES + 1;

            while ($remaining > 0 && ! feof($handle)) {
                $chunk = fread($handle, min($remaining, 8192));

                if ($chunk === false) {
                    throw new InvalidArgumentException('Unable to read the report.');
                }

                $contents .= $chunk;
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($handle);
        }

        if (strlen($contents) > self::MAX_REPORT_BYTES) {
            throw new InvalidArgumentException('Report exceeds the maximum allowed size.');
        }

        return $contents;
    }

    public function importProfile(array $data, int $id): void
    {
        if (isset($data['name']) && is_string($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        $validated = Validator::make($data, [
            'name' => ['sometimes', 'string', 'min:1', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('customers', 'email')->ignore($id)],
            'phone' => ['sometimes', 'string', 'regex:/^[0-9+\-\s()]{7,32}$/'],
        ])->validate();

        $attributes = array_intersect_key($validated, array_flip(self::ALLOWED_PROFILE_FIELDS));

        if ($attributes === []) {
            throw ValidationException::withMessages(['profile' => 'No valid profile fields were provided.']);
        }

        $attributes['updated_at'] = now();

        try {
            DB::transaction(function () use ($id, $attributes): void {
                $customer = DB::table('customers')->where('id', $id)->lockForUpdate()->first();

                if ($customer === null) {
                    throw new NotFoundHttpException('Customer not found.');
                }

                DB::table('customers')->where('id', $id)->update($attributes);
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueEmailViolation($exception)) {
                throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
            }

            throw $exception;
        }
    }

    private function isUniqueEmailViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'unique') && str_contains($message, 'email');
    }
}
