<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Str;

/**
 *
 */
class ProjectPolicy
{
    /**
     * @param $user
     * @param $ability
     * @return false|void
     */
    public function before($user, $ability)
    {
        // projects-viewany / projects-view / projects-create / projects-update / projects-delete.
        // Guard-independent check: admin API calls run under the 'sanctum' guard while the
        // permissions are stored under 'web' (hasPermissionTo would throw there).
        $ability = 'projects-' . Str::slug($ability, '-');
        if (!\App\Services\ModuleCreator\Governance::allows($user, $ability)) {
            return false;
        }
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Project $project): bool
    {
        return true;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Project $project): bool
    {
        return true;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Project $project): bool
    {
        return true;
    }
}
