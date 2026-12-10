<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repositories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('github_connection_id')->constrained()->cascadeOnDelete();
            $table->string('full_name')->index();
            $table->string('default_branch')->nullable();
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('poll_interval_minutes')->default(1);
            $table->timestamp('last_polled_at')->nullable();
            $table->string('pulls_etag')->nullable();
            $table->text('last_error')->nullable();
            $table->foreignId('ai_provider_id')->nullable()->constrained('ai_providers')->nullOnDelete();
            $table->timestamp('paused_until')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repositories');
    }
};
