<?php

namespace App\Models;

use App\Enums\AiProviderType;
use Database\Factories\AiProviderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, string>|null $extra_headers
 * @property AiProviderType $type
 */
#[Fillable(['user_id', 'name', 'type', 'base_url', 'api_key', 'model', 'extra_headers', 'priority', 'is_active'])]
#[Hidden(['api_key'])]
class AiProvider extends Model
{
    /** @use HasFactory<AiProviderFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'extra_headers' => 'array',
            'is_active' => 'boolean',
            'type' => AiProviderType::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Repository, $this> */
    public function repositories(): HasMany
    {
        return $this->hasMany(Repository::class, 'ai_provider_id');
    }

    /** @return HasMany<ReviewRun, $this> */
    public function reviewRuns(): HasMany
    {
        return $this->hasMany(ReviewRun::class);
    }
}
