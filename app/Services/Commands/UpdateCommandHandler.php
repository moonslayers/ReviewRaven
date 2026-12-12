<?php

namespace App\Services\Commands;

use App\Jobs\ReviewPullRequestJob;
use App\Models\PullRequest;
use App\Services\GitHub\PullRequestSyncService;

class UpdateCommandHandler
{
    public function handle(PullRequest $pr): void
    {
        // The command may arrive for a PR that is not persisted yet (or whose
        // row disappeared mid-run), so resolve it from GitHub before queueing.
        $pr = app(PullRequestSyncService::class)->ensure($pr);

        if (! $pr instanceof PullRequest) {
            return;
        }

        ReviewPullRequestJob::dispatch($pr->id, true)->onQueue('reviews');
    }
}
