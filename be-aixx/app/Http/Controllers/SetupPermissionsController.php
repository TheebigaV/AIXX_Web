<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Admin\PermissionSetupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SetupPermissionsController extends Controller
{
    /**
     * GET /api/setup-permissions — re-creates the admin permissions and gives them to the
     * Super Admin role. Only an admin who is already Super Admin may call it, and it gives
     * no role to anyone (it used to make any signed-in admin a Super Admin).
     */
    public function setup(Request $request, PermissionSetupService $setup): JsonResponse
    {
        $user = $request->user();

        if (!$user instanceof User || !$user->hasRole('Super Admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Only a Super Admin can run the permission setup.',
            ], 403);
        }

        $result = $setup->run();

        return response()->json([
            'success' => true,
            'message' => 'Permissions created and given to the Super Admin role.',
            'permissions_count' => $result['permissions_count'],
        ]);
    }

    /**
     * GET /api/setup-permissions-now — disabled. It needed no login and made the demo
     * admin accounts Super Admin. Use the server command instead:
     *   php artisan app:setup-permissions --email=<admin email>
     */
    public function setupNoAuth(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'This endpoint is disabled. Run "php artisan app:setup-permissions --email=<admin email>" on the server.',
        ], 410);
    }
}
