<?php

namespace App\Models;

use Database\Factories\PrCommandStateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $github_comment_id
 * @property Carbon|null $last_seen
 */
#[Fillable(['pull_request_id', 'github_comment_id', 'last_seen'])]
class PrCommandState extends Model
{
    /** @use HasFactory<PrCommandStateFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'last_seen' => 'datetime',
        ];
    }

    /** @return BelongsTo<PullRequest, $this> */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }
}
