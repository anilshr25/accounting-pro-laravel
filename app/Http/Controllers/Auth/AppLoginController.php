<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\OwnerUser\OwnerUser;
use App\Models\User\User;
use App\Services\LoginVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AppLoginController extends Controller
{
    public function login(Request $request, LoginVerification $verification)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = $request->email;
        $password = $request->password;

        $ownerUser = OwnerUser::where('email', $email)->first();

        if ($ownerUser && Hash::check($password, $ownerUser->password)) {

            if (! $ownerUser->is_active) {
                return response()->json([
                    'status' => 'INACTIVE',
                    'message' => [
                        'Your owner account is inactive.',
                    ],
                ], 403);
            }

            $verification->ensurePasswordLoginAllowed(
                (bool) $ownerUser->is_email_authentication_enabled,
                (bool) $ownerUser->is_mfa_enabled,
            );

            $ownerUser->tokens()
                ->where('name', 'mobile')
                ->delete();

            $token = $ownerUser->createToken('mobile')->plainTextToken;

            $ownerUser->update([
                'last_logged_in' => now(),
            ]);

            $businesses = $ownerUser->businesses()
                ->where('businesses.status', 'active')
                ->get()
                ->map(function ($business) {
                    return [
                        'tenant_id' => $business->tenant_id,
                        'business_id' => $business->id,
                        'business_name' => $business->name,
                        'role_id' => null,
                        'is_active' => true,
                    ];
                })
                ->values();

            return response()->json([
                'status' => 'OK',
                'message' => 'Login successful.',
                'data' => [
                    'id' => $ownerUser->id,
                    'name' => trim(
                        $ownerUser->first_name.' '.$ownerUser->last_name
                    ),
                    'email' => $ownerUser->email,
                    'user_type' => 'owner',
                    'token' => $token,
                    'last_tenant_id' => $ownerUser->last_tenant_id,
                    'businesses' => $businesses,
                ],
            ], 200);
        }

        $user = User::with('tenants.business')
            ->where('email', $email)
            ->first();

        if ($user && Hash::check($password, $user->password)) {

            if (! $user->is_active) {
                return response()->json([
                    'status' => 'INACTIVE',
                    'message' => [
                        'Your account is inactive.',
                    ],
                ], 403);
            }

            $verification->ensurePasswordLoginAllowed(
                (bool) $user->is_email_authentication_enabled,
                (bool) $user->is_mfa_enabled,
            );

            $user->tokens()
                ->where('name', 'mobile')
                ->delete();

            $token = $user->createToken('mobile')->plainTextToken;

            $user->update([
                'last_logged_in' => now(),
            ]);

            $businesses = $user->tenants
                ->where('pivot.is_active', true)
                ->where('business.status', 'active')
                ->map(function ($tenant) {
                    return [
                        'tenant_id' => $tenant->id,
                        'business_id' => $tenant->business?->id,
                        'business_name' => $tenant->business?->name,
                        'role_id' => $tenant->pivot->role_id,
                        'is_active' => (bool) $tenant->pivot->is_active,
                    ];
                })
                ->values();

            return response()->json([
                'status' => 'OK',
                'message' => 'Login successful.',
                'data' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'user_type' => 'user',
                    'token' => $token,
                    'last_tenant_id' => $user->last_tenant_id,
                    'businesses' => $businesses,
                ],
            ], 200);
        }

        return response()->json([
            'status' => 'NOT_FOUND',
            'message' => [
                'The provided credentials are incorrect.',
            ],
        ], 401);
    }

    public function doVerify(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'status' => 'Unauthorized',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user instanceof OwnerUser) {

            $businesses = $user->businesses()
                ->where('businesses.status', 'active')
                ->get()
                ->map(function ($business) {
                    return [
                        'tenant_id' => $business->tenant_id,
                        'business_id' => $business->id,
                        'business_name' => $business->name,
                        'role_id' => null,
                        'is_active' => true,
                    ];
                })
                ->values();

            return response()->json([
                'status' => 'OK',
                'data' => [
                    'id' => $user->id,
                    'name' => trim(
                        $user->first_name.' '.$user->last_name
                    ),
                    'email' => $user->email,
                    'user_type' => 'owner',
                    'last_tenant_id' => $user->last_tenant_id,
                    'businesses' => $businesses,
                ],
            ], 200);
        }

        if ($user instanceof User) {

            $user->load('tenants.business');

            $businesses = $user->tenants
                ->where('pivot.is_active', true)
                ->where('business.status', 'active')
                ->map(function ($tenant) {
                    return [
                        'tenant_id' => $tenant->id,
                        'business_id' => $tenant->business?->id,
                        'business_name' => $tenant->business?->name,
                        'role_id' => $tenant->pivot->role_id,
                        'is_active' => (bool) $tenant->pivot->is_active,
                    ];
                })
                ->values();

            return response()->json([
                'status' => 'OK',
                'data' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'user_type' => 'user',
                    'last_tenant_id' => $user->last_tenant_id,
                    'businesses' => $businesses,
                ],
            ], 200);
        }

        return response()->json([
            'status' => 'Unauthorized',
            'message' => 'Invalid authenticated user.',
        ], 401);
    }

    public function logout(Request $request)
    {
        $user = $request->user();

        if ($user && $user->currentAccessToken()) {
            $user->currentAccessToken()->delete();
        }

        return response()->json([
            'status' => 'OK',
            'message' => 'Logout successfully.',
        ], 200);
    }

    public function selectBusiness(Request $request)
    {
        $request->validate([
            'tenant_id' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! $user || ! $user->is_active) {
            return response()->json([
                'status' => 'Unauthorized',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $token = $user->currentAccessToken();

        if (! $token) {
            return response()->json([
                'status' => 'Unauthorized',
                'message' => 'Invalid access token.',
            ], 401);
        }

        if ($user instanceof OwnerUser) {

            $business = $user->businesses()
                ->where('businesses.tenant_id', $request->tenant_id)
                ->where('businesses.status', 'active')
                ->first();

            if (! $business) {
                return response()->json([
                    'status' => 'NO_BUSINESS',
                    'message' => 'This business is not assigned to this owner.',
                ], 403);
            }

            $user->update([
                'last_tenant_id' => $business->tenant_id,
            ]);

            $token->selected_tenant_id = $business->tenant_id;
            $token->save();

            return response()->json([
                'status' => 'OK',
                'message' => 'Business selected successfully.',
                'data' => [
                    'tenant_id' => $business->tenant_id,
                    'business_id' => $business->id,
                    'business_name' => $business->name,
                    'role_id' => null,
                    'user_type' => 'owner',
                ],
            ], 200);
        }

        if ($user instanceof User) {

            $tenant = $user->tenants()
                ->where('tenants.id', $request->tenant_id)
                ->whereHas('business', fn ($query) => $query->where('businesses.status', 'active'))
                ->wherePivot('is_active', true)
                ->with('business')
                ->first();

            if (! $tenant) {
                return response()->json([
                    'status' => 'NO_BUSINESS',
                    'message' => 'This business is not assigned to this user.',
                ], 403);
            }

            $user->update([
                'last_tenant_id' => $tenant->id,
            ]);

            $token->selected_tenant_id = $tenant->id;
            $token->save();

            return response()->json([
                'status' => 'OK',
                'message' => 'Business selected successfully.',
                'data' => [
                    'tenant_id' => $tenant->id,
                    'business_id' => $tenant->business?->id,
                    'business_name' => $tenant->business?->name,
                    'role_id' => $tenant->pivot->role_id,
                    'user_type' => 'user',
                ],
            ], 200);
        }

        return response()->json([
            'status' => 'Unauthorized',
        ], 401);
    }
}
