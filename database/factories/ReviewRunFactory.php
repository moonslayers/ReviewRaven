<?php

namespace Database\Factories;

use App\Models\AiProvider;
use App\Models\PullRequest;
use App\Models\ReviewRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRun>
 */
class ReviewRunFactory extends Factory
{
    public function definition(): array
    {
        return [
            'pull_request_id' => PullRequest::factory(),
            'ai_provider_id' => AiProvider::factory(),
            'model' => 'gpt-4o-mini',
            'status' => 'pending',
            'tokens_in' => 0,
            'tokens_out' => 0,
            'cost_estimate' => 0,
        ];
    }
}
