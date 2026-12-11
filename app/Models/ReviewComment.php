<?php

namespace App\Models;

use App\Enums\ReviewCommentStatus;
use Database\Factories\ReviewCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property ReviewCommentStatus $status
 */
#[Fillable(['pull_request_id', 'review_run_id', 'github_comment_id', 'github_thread_id', 'path', 'line', 'body_hash', 'cause_hash', 'title', 'commit_sha', 'status'])]
class ReviewComment extends Model
{
    /** @use HasFactory<ReviewCommentFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => ReviewCommentStatus::class,
        ];
    }

    /** @return BelongsTo<PullRequest, $this> */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }

    /** @return BelongsTo<ReviewRun, $this> */
    public function reviewRun(): BelongsTo
    {
        return $this->belongsTo(ReviewRun::class);
    }
}
