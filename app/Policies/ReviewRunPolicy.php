<?php

namespace App\Policies;

use App\Models\ReviewRun;
use App\Models\User;

class ReviewRunPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ReviewRun $run): bool
    {
        return $run->pullRequest?->repository?->githubConnection?->user_id === $user->id;
    }

    public function update(User $user, ReviewRun $run): bool
    {
        return $run->pullRequest?->repository?->githubConnection?->user_id === $user->id;
    }

    public function delete(User $user, ReviewRun $run): bool
    {
        return $run->pullRequest?->repository?->githubConnection?->user_id === $user->id;
    }
}
