<?php

namespace Database\Factories;

use App\Models\GithubConnection;
use App\Models\Repository;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Repository>
 */
class RepositoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'github_connection_id' => GithubConnection::factory(),
            'full_name' => fake()->userName().'/'.fake()->slug(),
            'default_branch' => 'main',
            'is_active' => true,
            'poll_interval_minutes' => 5,
        ];
    }
}
