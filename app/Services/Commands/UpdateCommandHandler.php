<?php

namespace App\Services\Commands;

use App\Jobs\ReviewPullRequestJob;
use App\Models\PullRequest;

class UpdateCommandHandler
{
    public function handle(PullRequest $pr): void
    {
        ReviewPullRequestJob::dispatch($pr->id, true)->onQueue('reviews');
    }
}
