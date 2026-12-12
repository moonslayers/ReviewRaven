<?php

namespace App\Models;

use Database\Factories\RepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $full_name
 * @property string $default_branch
 * @property bool|null $auto_review_on_update
 * @property int $poll_interval_minutes
 * @property Carbon|null $last_polled_at
 * @property Carbon|null $paused_until
 */
#[Fillable(['github_connection_id', 'full_name', 'default_branch', 'is_active', 'auto_review_on_update', 'poll_interval_minutes', 'last_polled_at', 'pulls_etag', 'last_error', 'ai_provider_id', 'paused_until'])]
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

    /**
     * Tri-state override: null inherits from the user's AgentSetting, while
     * true/false force the value. A plain boolean cast would collapse null to
     * false and silently break inheritance, so null is preserved explicitly.
     *
     * @return Attribute<?bool, ?bool>
     */
    protected function autoReviewOnUpdate(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): ?bool => $value === null ? null : (bool) $value,
            set: static fn (mixed $value): ?bool => $value === null ? null : (bool) $value,
        );
    }

    /** @return BelongsTo<GithubConnection, $this> */
    public function githubConnection(): BelongsTo
    {
        return $this->belongsTo(GithubConnection::class, 'github_connection_id');
    }

    /** @return BelongsTo<AiProvider, $this> */
    public function aiProvider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }

    /** @return HasMany<PullRequest, $this> */
    public function pullRequests(): HasMany
    {
        return $this->hasMany(PullRequest::class);
    }

    /**
     * @param  Builder<Repository>  $query
     * @return Builder<Repository>
     */
    public function scopePollable(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(function (Builder $q): void {
                $q->whereNull('paused_until')->orWhere('paused_until', '<=', now());
            });
    }

    /**
     * Per-repository override wins; otherwise the user's agent setting applies,
     * and finally the application default (true preserves the existing behavior).
     */
    public function shouldAutoReviewOnUpdate(?AgentSetting $settings = null): bool
    {
        $override = $this->auto_review_on_update;

        if ($override !== null) {
            return $override;
        }

        if ($settings !== null) {
            return (bool) $settings->auto_review;
        }

        return (bool) config('reviewraven.auto_review', true);
    }
}
