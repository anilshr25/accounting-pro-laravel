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

        if ($request->is('api/mobile/*')) {
            $user = $request->user('sanctum');
            $tenantId = $user?->currentAccessToken()?->selected_tenant_id;
        } else {
            $user = auth('owner')->user() ?? auth('user')->user();
            $tenantId = $request->session()->get('tenant_id');

            if ($request->routeIs('ledger.pdf', 'customer.export.download', 'supplier.export.download') && $this->hasValidSignedRequest($request)) {
                $tenantId = (string) $request->query('business');
            }
        }

        if ($user instanceof OwnerUser && $user->is_active) {
            return $next($request);
        }

        if (! $user instanceof User || ! $user->is_active) {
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

    private function hasValidSignedRequest(Request $request): bool
    {
        if ($request->routeIs('customer.export.download', 'supplier.export.download')) {
            return $request->hasValidRelativeSignature();
        }

        return $request->hasValidSignature();
    }
}
