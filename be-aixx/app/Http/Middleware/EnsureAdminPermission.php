<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ModuleCreator\Governance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `admin.can:<permission>`: the signed-in admin must hold the permission
 * (directly or through a role such as Super Admin). Uses the same guard-independent check
 * as the Module Creator.
 */
class EnsureAdminPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (!$user instanceof User || !Governance::allows($user, $permission)) {
            return response()->json([
                'message' => 'You do not have permission to do this.',
                'required_permission' => $permission,
            ], 403);
        }

        return $next($request);
    }
}
