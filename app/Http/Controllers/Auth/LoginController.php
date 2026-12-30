<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\OwnerUser\OwnerUser;
use App\Models\User\User;
use App\Services\LoginVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class LoginController extends Controller
{
    public function checkVerificationEnabled(LoginRequest $request, LoginVerification $verification)
    {
        if (! $verification->validCaptcha($request->token)) {
            return response(['status' => 'ERROR', 'message' => 'Please retry verification.'], 422);
        }

        $email = $request->email;
        $password = $request->password;

        $owner = OwnerUser::where('email', $email)->first();

        if ($owner && Hash::check($password, $owner->password)) {

            if (! $owner->is_active) {
                return response([
                    'status' => 'NOT_VERIFIED',
                    'message' => 'Email not verified. Please verify your email.',
                ], 200);
            }

            $verification->ensurePasswordLoginAllowed(
                (bool) $owner->is_email_authentication_enabled,
                (bool) $owner->is_mfa_enabled,
            );

            $verification->issue($request->token, $email, 'owner', $owner->id);

            return response([
                'status' => 'OK',
                'message' => 'Verification successful.',
                'data' => [
                    'id' => $owner->id,
                    'name' => trim(
                        $owner->first_name.' '.$owner->last_name
                    ),
                    'email' => $owner->email,
                    'user_type' => 'owner',
                    'is_login_verified' => (bool) $owner->is_login_verified,
                    'is_mfa_enabled' => (bool) $owner->is_mfa_enabled,
                    'is_email_authentication_enabled' => (bool) $owner->is_email_authentication_enabled,
                    'is_active' => (bool) $owner->is_active,
                ],
            ], 200);
        }

        $user = User::where('email', $email)->first();

        if ($user && Hash::check($password, $user->password)) {

            if (! $user->is_active) {
                return response([
                    'status' => 'NOT_VERIFIED',
                    'message' => 'Email not verified. Please verify your email.',
                ], 200);
            }

            $verification->ensurePasswordLoginAllowed(
                (bool) $user->is_email_authentication_enabled,
                (bool) $user->is_mfa_enabled,
            );

            $verification->issue($request->token, $email, 'user', $user->id);

            return response([
                'status' => 'OK',
                'message' => 'Verification successful.',
                'data' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'user_type' => 'user',
                    'is_login_verified' => (bool) $user->is_login_verified,
                    'is_mfa_enabled' => (bool) $user->is_mfa_enabled,
                    'is_email_authentication_enabled' => (bool) $user->is_email_authentication_enabled,
                    'is_active' => (bool) $user->is_active,
                ],
            ], 200);
        }

        return response([
            'status' => 'NOT_FOUND',
            'message' => [
                'The provided credentials are incorrect.',
            ],
        ], 200);
    }

    public function login(LoginRequest $request, LoginVerification $verification)
    {
        $proof = $verification->consume($request->token, $request->email);
        if (! $proof || $request->header('X-Session-Context', $proof[0]) !== $proof[0]) {
            return response(['status' => 'ERROR', 'message' => 'Please verify your login again.'], 403);
        }

        $email = $request->email;
        $password = $request->password;

        $owner = OwnerUser::where('email', $email)->first();

        if ($owner && Hash::check($password, $owner->password)) {

            if (! $owner->is_active) {
                return response([
                    'status' => 'INACTIVE',
                    'message' => [
                        'Your owner account is inactive.',
                    ],
                ], 403);
            }

            if ($proof !== ['owner', $owner->id]) {
                return response(['status' => 'ERROR', 'message' => 'Please verify your login again.'], 403);
            }
            $verification->ensurePasswordLoginAllowed(
                (bool) $owner->is_email_authentication_enabled,
                (bool) $owner->is_mfa_enabled,
            );

            if (Auth::guard('user')->check()) {
                Auth::guard('user')->logoutCurrentDevice();
            }
            Auth::guard('owner')->login($owner);

            $request->session()->forget(['tenant_id', 'business_id', 'role_id', 'user_id', 'user_type']);
            $request->session()->regenerate();

            $businesses = $owner->businesses()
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

            return response([
                'status' => 'OK',
                'message' => 'Login successful.',
                'data' => [
                    'id' => $owner->id,
                    'name' => trim(
                        $owner->first_name.' '.$owner->last_name
                    ),
                    'email' => $owner->email,
                    'user_type' => 'owner',
                    'last_tenant_id' => $owner->last_tenant_id,
                    'businesses' => $businesses,
                ],
            ], 200);
        }

        $user = User::with('tenants.business')
            ->where('email', $email)
            ->first();

        if ($user && Hash::check($password, $user->password)) {

            if (! $user->is_active) {
                return response([
                    'status' => 'INACTIVE',
                    'message' => [
                        'Your account is inactive.',
                    ],
                ], 403);
            }

            if ($proof !== ['user', $user->id]) {
                return response(['status' => 'ERROR', 'message' => 'Please verify your login again.'], 403);
            }
            $verification->ensurePasswordLoginAllowed(
                (bool) $user->is_email_authentication_enabled,
                (bool) $user->is_mfa_enabled,
            );

            if (Auth::guard('owner')->check()) {
                Auth::guard('owner')->logoutCurrentDevice();
            }
            Auth::guard('user')->login($user);

            $request->session()->forget(['tenant_id', 'business_id', 'role_id', 'user_id', 'user_type']);
            $request->session()->regenerate();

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

            return response([
                'status' => 'OK',
                'message' => 'Login successful.',
                'data' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'user_type' => 'user',
                    'is_active' => (bool) $user->is_active,
                    'last_tenant_id' => $user->last_tenant_id,
                    'businesses' => $businesses,
                ],
            ], 200);
        }

        return response([
            'status' => 'NOT_FOUND',
            'message' => [
                'The provided credentials are incorrect.',
            ],
        ], 401);
    }

    public function verify()
    {
        if (Auth::guard('owner')->check()) {

            $owner = Auth::guard('owner')->user();

            return response([
                'status' => 'OK',
                'data' => [
                    'id' => $owner->id,
                    'name' => trim(
                        $owner->first_name.' '.$owner->last_name
                    ),
                    'email' => $owner->email,
                    'user_type' => 'owner',
                ],
            ], 200);
        }

        if (Auth::guard('user')->check()) {

            $user = Auth::guard('user')->user();

            return response([
                'status' => 'OK',
                'data' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'user_type' => 'user',
                ],
            ], 200);
        }

        return response([
            'status' => 'UNAUTHORIZED',
        ], 401);
    }

    public function logout(Request $request)
    {
        Auth::guard('owner')->logout();
        Auth::guard('user')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response([
            'status' => 'OK',
            'message' => 'Logout successfully.',
        ], 200);
    }

    public function selectBusiness(Request $request)
    {
        $request->validate([
            'tenant_id' => ['required', 'string'],
        ]);

        if (Auth::guard('owner')->check()) {

            $owner = Auth::guard('owner')->user();

            if (! $owner instanceof OwnerUser) {
                $owner = OwnerUser::find(
                    Auth::guard('owner')->id()
                );
            }

            if (! $owner || ! $owner->is_active) {
                return response()->json([
                    'status' => 'UNAUTHORIZED',
                ], 401);
            }

            $business = $owner->businesses()
                ->where('businesses.tenant_id', $request->tenant_id)
                ->where('businesses.status', 'active')
                ->first();

            if (! $business) {
                return response()->json([
                    'status' => 'NO_BUSINESS',
                    'message' => 'This business is not assigned to this owner.',
                ], 403);
            }

            $owner->update([
                'last_tenant_id' => $business->tenant_id,
            ]);

            session()->put([
                'tenant_id' => $business->tenant_id,
                'business_id' => $business->id,
                'user_type' => 'owner',
                'user_id' => $owner->id,
            ]);

            return response()->json([
                'status' => 'OK',
                'message' => 'Business selected successfully.',
                'data' => [
                    'tenant_id' => $business->tenant_id,
                    'business_id' => $business->id,
                    'business_name' => $business->name,
                    'user_type' => 'owner',
                ],
            ]);
        }

        if (Auth::guard('user')->check()) {

            $user = Auth::guard('user')->user();

            if (! $user instanceof User) {
                $user = User::find(
                    Auth::guard('user')->id()
                );
            }

            if (! $user || ! $user->is_active) {
                return response()->json([
                    'status' => 'UNAUTHORIZED',
                ], 401);
            }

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

            session()->put([
                'tenant_id' => $tenant->id,
                'business_id' => $tenant->business?->id,
                'user_type' => 'user',
                'user_id' => $user->id,
                'role_id' => $tenant->pivot->role_id,
            ]);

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
            ]);
        }

        return response()->json([
            'status' => 'UNAUTHORIZED',
        ], 401);
    }

    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (Auth::guard('owner')->check()) {

            $owner = OwnerUser::find(
                Auth::guard('owner')->id()
            );

            if (! $owner) {
                return response()->json([
                    'status' => 'UNAUTHORIZED',
                    'message' => [
                        'Please login first.',
                    ],
                ], 401);
            }

            if (! Hash::check(
                $request->current_password,
                $owner->password
            )) {
                return response()->json([
                    'status' => 'ERROR',
                    'message' => [
                        'Current password is incorrect.',
                    ],
                ], 422);
            }

            $owner->password = Hash::make(
                $request->new_password
            );

            $owner->save();

            return response()->json([
                'status' => 'OK',
                'message' => 'Password changed successfully.',
            ], 200);
        }

        if (Auth::guard('user')->check()) {

            $user = User::find(
                Auth::guard('user')->id()
            );

            if (! $user) {
                return response()->json([
                    'status' => 'UNAUTHORIZED',
                    'message' => [
                        'Please login first.',
                    ],
                ], 401);
            }

            if (! Hash::check(
                $request->current_password,
                $user->password
            )) {
                return response()->json([
                    'status' => 'ERROR',
                    'message' => [
                        'Current password is incorrect.',
                    ],
                ], 422);
            }

            $user->password = Hash::make(
                $request->new_password
            );

            $user->save();

            return response()->json([
                'status' => 'OK',
                'message' => 'Password changed successfully.',
            ], 200);
        }

        return response()->json([
            'status' => 'UNAUTHORIZED',
            'message' => [
                'Please login first.',
            ],
        ], 401);
    }
}
