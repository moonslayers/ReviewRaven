<?php

namespace App\Models;

use Database\Factories\AgentSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'instructions', 'extra_instructions', 'min_severity', 'max_inline_comments', 'ignored_paths', 'review_event', 'language'])]
class AgentSetting extends Model
{
    /** @use HasFactory<AgentSettingFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'ignored_paths' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
