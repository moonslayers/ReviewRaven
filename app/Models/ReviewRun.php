<?php

namespace App\Models;

use App\Enums\ReviewRunStatus;
use Database\Factories\ReviewRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['pull_request_id', 'ai_provider_id', 'model', 'status', 'head_sha', 'tokens_in', 'tokens_out', 'cost_estimate', 'github_review_id', 'error', 'summary', 'started_at', 'finished_at'])]
class ReviewRun extends Model
{
    /** @use HasFactory<ReviewRunFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'cost_estimate' => 'decimal:6',
            'status' => ReviewRunStatus::class,
        ];
    }

    /** @return BelongsTo<PullRequest, $this> */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }

    /** @return BelongsTo<AiProvider, $this> */
    public function aiProvider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }
}
