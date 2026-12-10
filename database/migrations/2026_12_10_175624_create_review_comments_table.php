<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pull_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('github_comment_id')->nullable();
            $table->string('path');
            $table->unsignedInteger('line')->nullable();
            $table->string('body_hash');
            $table->string('commit_sha');
            $table->string('status')->default('active');
            $table->timestamps();

            $table->index(['pull_request_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_comments');
    }
};
