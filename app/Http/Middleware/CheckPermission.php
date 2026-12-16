<?php

namespace App\Http\Middleware;

use App\Models\OwnerUser\OwnerUser;
use App\Models\User\User;
use App\Repositories\StaffMembershipRepository;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    public function handle(
        Request $request,
        Closure $next,
        string $permissionName,
        ?string $permissionType = null
    ): Response {

        if (auth('owner')->user()?->is_active) {
            return $next($request);
        }

        $user = null;
        $tenantId = null;

        if (auth('sanctum')->check()) {

            $authenticatedUser = auth('sanctum')->user();

            if ($authenticatedUser instanceof OwnerUser && $authenticatedUser->is_active) {
                return $next($request);
            }

            if (! $authenticatedUser instanceof User) {
                return response()->json([
                    'status' => 'UNAUTHORIZED',
                    'message' => 'Invalid authenticated user.',
                ], 401);
            }

            $user = $authenticatedUser;

            $token = $user->currentAccessToken();

            $tenantId = $token?->selected_tenant_id;
        } elseif (auth('user')->check()) {

            $user = auth('user')->user();

            $tenantId = session('tenant_id');
        }

        if (! $user || ! $user->is_active) {
            return response()->json([
                'status' => 'Unauthorized',
                'message' => 'Authentication required.',
            ], 401);
        }

        if (! $tenantId) {
            return response()->json([
                'status' => 'NO_BUSINESS',
                'message' => 'Please select a business first.',
            ], 403);
        }

        if (! $permissionName || ! $permissionType) {
            return response()->json([
                'status' => 'FORBIDDEN',
                'message' => 'Invalid permission format.',
            ], 403);
        }

        $hasPermission = app(StaffMembershipRepository::class)
            ->permits($user->id, $tenantId, $permissionName, $permissionType);

        if (! $hasPermission) {
            return response()->json([
                'status' => 'FORBIDDEN',
                'message' => 'You do not have permission to perform this action.',
            ], 403);
        }

        return $next($request);
    }
}
