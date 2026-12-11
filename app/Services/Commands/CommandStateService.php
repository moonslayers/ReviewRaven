<?php

namespace App\Services\Commands;

use App\Models\PrCommandState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CommandStateService
{
    public function isProcessed(int $pullRequestId, string $githubCommentId): bool
    {
        return PrCommandState::query()
            ->where('pull_request_id', $pullRequestId)
            ->where('github_comment_id', $githubCommentId)
            ->exists();
    }

    public function markProcessed(int $pullRequestId, string $githubCommentId): PrCommandState
    {
        return PrCommandState::updateOrCreate(
            ['github_comment_id' => $githubCommentId],
            ['pull_request_id' => $pullRequestId, 'last_seen' => Carbon::now()],
        );
    }

    public function lastCommentId(int $pullRequestId): ?int
    {
        $max = PrCommandState::query()
            ->where('pull_request_id', $pullRequestId)
            ->max(DB::raw('CAST(github_comment_id AS UNSIGNED)'));

        return $max !== null ? (int) $max : null;
    }
}
