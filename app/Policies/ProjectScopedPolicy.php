<?php

namespace App\Policies;

use App\Models\Contracts\ProjectScoped;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Access follows project membership. A non-member gets 404 so a project's existence is not revealed.
 * Members can read, create and run. Owners can also change and delete.
 */
final class ProjectScopedPolicy
{
    public function view(User $user, ProjectScoped $model): Response
    {
        return $model->owningProject()->roleOf($user) ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, ProjectScoped $model): Response
    {
        return $this->owner($user, $model);
    }

    public function delete(User $user, ProjectScoped $model): Response
    {
        return $this->owner($user, $model);
    }

    private function owner(User $user, ProjectScoped $model): Response
    {
        return match ($model->owningProject()->roleOf($user)) {
            'owner' => Response::allow(),
            null => Response::denyAsNotFound(),
            default => Response::deny('Only a project owner can do this.'),
        };
    }
}
