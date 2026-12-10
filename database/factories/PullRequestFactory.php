<?php

namespace Database\Factories;

use App\Models\PullRequest;
use App\Models\Repository;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PullRequest>
 */
class PullRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'repository_id' => Repository::factory(),
            'number' => fake()->unique()->numberBetween(1, 9999),
            'head_sha' => fake()->sha1(),
            'state' => 'open',
            'is_draft' => false,
            'review_status' => 'pending',
        ];
    }
}
