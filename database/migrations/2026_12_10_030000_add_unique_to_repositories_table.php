<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('repositories') && ! Schema::hasIndex('repositories', ['github_connection_id', 'full_name'])) {
            Schema::table('repositories', function (Blueprint $table) {
                $table->unique(['github_connection_id', 'full_name']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('repositories') && Schema::hasIndex('repositories', ['github_connection_id', 'full_name'])) {
            Schema::table('repositories', function (Blueprint $table) {
                $table->dropUnique(['github_connection_id', 'full_name']);
            });
        }
    }
};
