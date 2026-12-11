<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pr_command_states', function (Blueprint $table) {
            $table->index('pull_request_id');
        });
    }

    public function down(): void
    {
        Schema::table('pr_command_states', function (Blueprint $table) {
            $table->dropIndex(['pull_request_id']);
        });
    }
};
