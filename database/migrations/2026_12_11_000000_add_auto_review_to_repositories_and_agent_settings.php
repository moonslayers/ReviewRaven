<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->boolean('auto_review_on_update')->nullable();
        });

        Schema::table('agent_settings', function (Blueprint $table) {
            $table->boolean('auto_review')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn('auto_review_on_update');
        });

        Schema::table('agent_settings', function (Blueprint $table) {
            $table->dropColumn('auto_review');
        });
    }
};
