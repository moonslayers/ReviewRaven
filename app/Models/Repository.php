<?php

namespace App\Models;

use Database\Factories\RepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['github_connection_id', 'full_name', 'default_branch', 'is_active', 'poll_interval_minutes', 'last_polled_at', 'pulls_etag', 'last_error', 'ai_provider_id', 'paused_until'])]
class Repository extends Model
{
    /** @use HasFactory<RepositoryFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => false,
        'poll_interval_minutes' => 1,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_polled_at' => 'datetime',
            'paused_until' => 'datetime',
        ];
    }

    public function githubConnection(): BelongsTo
    {
        return $this->belongsTo(GithubConnection::class, 'github_connection_id');
    }

    public function aiProvider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }

    public function pullRequests(): HasMany
    {
        return $this->hasMany(PullRequest::class);
    }
}
