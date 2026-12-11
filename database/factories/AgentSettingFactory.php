<?php

namespace Database\Factories;

use App\Models\AgentSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentSetting>
 */
class AgentSettingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'instructions' => fake()->sentence(),
            'extra_instructions' => null,
            'min_severity' => 'info',
            'max_inline_comments' => 10,
            'review_event' => 'COMMENT',
            'language' => 'en',
            'auto_review' => true,
            'allowed_command_users' => null,
        ];
    }
}
