<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_comments', function (Blueprint $table) {
            $table->string('cause_hash', 64)->nullable()->after('body_hash');
            $table->string('title')->nullable()->after('cause_hash');
            $table->index(['pull_request_id', 'cause_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('review_comments', function (Blueprint $table) {
            $table->dropIndex(['pull_request_id', 'cause_hash']);
            $table->dropColumn(['cause_hash', 'title']);
        });
    }
};
