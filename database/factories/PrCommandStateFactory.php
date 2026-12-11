<?php

namespace Database\Factories;

use App\Models\PrCommandState;
use App\Models\PullRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrCommandState>
 */
class PrCommandStateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'pull_request_id' => PullRequest::factory(),
            'github_comment_id' => (string) fake()->unique()->numberBetween(100000, 999999),
            'last_seen' => now(),
        ];
    }
}
