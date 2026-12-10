<?php

use App\Services\AI\ReviewRavenPrompt;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('agent_settings')
            ->where(function ($query) {
                $query->whereNull('instructions')
                    ->orWhereIn('instructions', ['', 'Review carefully.']);
            })
            ->update(['instructions' => ReviewRavenPrompt::defaultInstructions()]);
    }

    public function down(): void
    {
        DB::table('agent_settings')
            ->where('instructions', ReviewRavenPrompt::defaultInstructions())
            ->update(['instructions' => 'Review carefully.']);
    }
};
