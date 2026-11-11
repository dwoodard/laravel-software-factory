<?php

namespace App\Policies;

use App\Models\ToolDefinition;
use App\Models\User;

/** The tool registry is global: anyone signed in can read it, only admins (via Gate::before) can change it. */
final class ToolPolicy
{
    public function view(User $user, ToolDefinition $tool): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ToolDefinition $tool): bool
    {
        return false;
    }

    public function delete(User $user, ToolDefinition $tool): bool
    {
        return false;
    }
}
