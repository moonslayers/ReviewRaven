<?php

namespace App\Models;

use App\Enums\PullRequestReviewStatus;
use App\Enums\PullRequestState;
use Database\Factories\PullRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property PullRequestReviewStatus $review_status
 * @property PullRequestState $state
 */
#[Fillable(['repository_id', 'number', 'head_sha', 'last_reviewed_sha', 'state', 'is_draft', 'last_seen_at', 'review_status', 'github_review_id', 'review_version'])]
class PullRequest extends Model
{
    /** @use HasFactory<PullRequestFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'is_draft' => 'boolean',
            'last_seen_at' => 'datetime',
            'state' => PullRequestState::class,
            'review_status' => PullRequestReviewStatus::class,
        ];
    }

    /** @return BelongsTo<Repository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /** @return HasMany<ReviewRun, $this> */
    public function reviewRuns(): HasMany
    {
        return $this->hasMany(ReviewRun::class);
    }

    /** @return HasMany<ReviewComment, $this> */
    public function reviewComments(): HasMany
    {
        return $this->hasMany(ReviewComment::class);
    }
}
