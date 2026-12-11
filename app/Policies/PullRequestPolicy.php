<?php

namespace App\Policies;

use App\Models\PullRequest;
use App\Models\User;

class PullRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, PullRequest $pr): bool
    {
        return $pr->repository?->githubConnection?->user_id === $user->id;
    }

    public function update(User $user, PullRequest $pr): bool
    {
        return $pr->repository?->githubConnection?->user_id === $user->id;
    }

    public function delete(User $user, PullRequest $pr): bool
    {
        return $pr->repository?->githubConnection?->user_id === $user->id;
    }
}
