<?php

namespace App\Policies;

use App\Models\AgentSetting;
use App\Models\User;

class AgentSettingPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, AgentSetting $setting): bool
    {
        return $setting->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, AgentSetting $setting): bool
    {
        return $setting->user_id === $user->id;
    }

    public function delete(User $user, AgentSetting $setting): bool
    {
        return $setting->user_id === $user->id;
    }
}
