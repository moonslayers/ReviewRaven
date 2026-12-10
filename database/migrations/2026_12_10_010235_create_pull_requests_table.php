<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pull_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('head_sha');
            $table->string('last_reviewed_sha')->nullable();
            $table->string('state')->default('open');
            $table->boolean('is_draft')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->string('review_status')->default('pending');
            $table->timestamps();
            $table->unique(['repository_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pull_requests');
    }
};
