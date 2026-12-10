<?php

namespace Database\Factories;

use App\Models\PullRequest;
use App\Models\ReviewComment;
use App\Models\ReviewRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewComment>
 */
class ReviewCommentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'pull_request_id' => PullRequest::factory(),
            'review_run_id' => ReviewRun::factory(),
            'github_comment_id' => (string) fake()->numberBetween(100000, 999999),
            'path' => 'src/'.fake()->word().'.php',
            'line' => fake()->numberBetween(1, 200),
            'body_hash' => hash('sha256', fake()->sentence()),
            'commit_sha' => fake()->sha1(),
            'status' => 'active',
        ];
    }
}
