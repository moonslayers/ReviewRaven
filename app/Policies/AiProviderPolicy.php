<?php

namespace App\Policies;

use App\Models\AiProvider;
use App\Models\User;

class AiProviderPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, AiProvider $provider): bool
    {
        return $provider->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, AiProvider $provider): bool
    {
        return $provider->user_id === $user->id;
    }

    public function delete(User $user, AiProvider $provider): bool
    {
        return $provider->user_id === $user->id;
    }
}
