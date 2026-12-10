<?php

namespace Database\Factories;

use App\Models\GithubConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GithubConnection>
 */
class GithubConnectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'label' => fake()->word(),
            'token' => 'ghp_'.fake()->sha256(),
            'github_login' => fake()->userName(),
            'scopes' => ['repo'],
            'is_active' => true,
        ];
    }
}
