<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('github_connections', 'scopes')) {
            // migrate existing string data to json array
            $rows = DB::table('github_connections')->get(['id', 'scopes']);
            foreach ($rows as $row) {
                $val = $row->scopes;
                if ($val === null) {
                    continue;
                }
                if (is_string($val) && ! str_starts_with(trim($val), '[')) {
                    $arr = array_values(array_filter(array_map('trim', explode(',', $val))));
                    DB::table('github_connections')->where('id', $row->id)->update(['scopes' => json_encode($arr)]);
                }
            }
            Schema::table('github_connections', function (Blueprint $table) {
                $table->json('scopes')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        Schema::table('github_connections', function (Blueprint $table) {
            $table->string('scopes')->nullable()->change();
        });
    }
};
