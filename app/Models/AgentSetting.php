<?php

namespace App\Models;

use App\Enums\ReviewEvent;
use App\Enums\Severity;
use Database\Factories\AgentSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property array<int, string>|null $ignored_paths
 * @property bool $auto_review
 * @property Severity $min_severity
 * @property ReviewEvent $review_event
 */
#[Fillable(['user_id', 'instructions', 'extra_instructions', 'min_severity', 'max_inline_comments', 'ignored_paths', 'review_event', 'language', 'auto_review', 'allowed_command_users'])]
class AgentSetting extends Model
{
    /** @use HasFactory<AgentSettingFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'auto_review' => true,
    ];

    protected function casts(): array
    {
        return [
            'ignored_paths' => 'array',
            'auto_review' => 'boolean',
            'allowed_command_users' => 'array',
            'min_severity' => Severity::class,
            'review_event' => ReviewEvent::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
