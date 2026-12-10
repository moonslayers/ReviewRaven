<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pull_requests', function (Blueprint $table) {
            $table->string('github_review_id')->nullable()->after('review_status');
        });

        Schema::table('review_runs', function (Blueprint $table) {
            $table->string('head_sha')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('review_runs', function (Blueprint $table) {
            $table->dropColumn('head_sha');
        });

        Schema::table('pull_requests', function (Blueprint $table) {
            $table->dropColumn('github_review_id');
        });
    }
};
