<?php

namespace App\Policies;

use App\Models\Repository;
use App\Models\User;

class RepositoryPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Repository $repository): bool
    {
        return $repository->githubConnection?->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Repository $repository): bool
    {
        return $repository->githubConnection?->user_id === $user->id;
    }

    public function delete(User $user, Repository $repository): bool
    {
        return $repository->githubConnection?->user_id === $user->id;
    }
}
