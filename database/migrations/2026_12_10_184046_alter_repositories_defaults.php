<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->boolean('is_active')->default(false)->change();
            $table->unsignedInteger('poll_interval_minutes')->default(1)->change();
        });
    }

    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->change();
            $table->unsignedInteger('poll_interval_minutes')->default(5)->change();
        });
    }
};
