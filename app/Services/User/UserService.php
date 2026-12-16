<?php

namespace App\Services\User;

use App\Helpers\TenantAccessService;
use App\Http\Resources\User\UserResource;
use App\Models\User\User;
use App\Repositories\StaffMembershipRepository;
use App\Services\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserService extends Service
{
    protected $user;

    protected $tenantAccess;

    public function __construct(
        User $user,
        TenantAccessService $tenantAccess,
        private StaffMembershipRepository $memberships
    ) {
        $this->user = $user;
        $this->tenantAccess = $tenantAccess;
    }

    public function paginate($request, $limit = 25)
    {
        $tenantId = $this->tenantAccess->selectedTenantId($request);

        if (! $tenantId) {
            throw ValidationException::withMessages([
                'tenant_id' => [
                    'No business selected.',
                ],
            ]);
        }

        $this->tenantAccess->ensureCallerCanAccessTenant($tenantId);

        $users = $this->user
            ->with([
                'tenants' => fn ($q) => $q->where('tenants.id', $tenantId)->with('business'),
                'tenantUsers' => fn ($q) => $q->where('tenant_id', $tenantId)->with('role.permissions'),
            ])
            ->whereHas('tenantUsers', function ($query) use ($tenantId) {
                $query->where('tenant_id', $tenantId);
            })
            ->when($request->filled('name'), function ($query) use ($request) {
                $query->where(function ($query) use ($request) {
                    $query->where('name', 'like', '%'.$request->name.'%')
                        ->orWhere('email', 'like', '%'.$request->name.'%');
                });
            })
            ->orderByDesc('id')
            ->paginate(max(1, min(100, $limit)));

        return UserResource::collection($users);
    }

    public function store($data)
    {
        if (isset($data['memberships'])) {
            $owner = auth('owner')->user();
            abort_unless($owner?->is_active && $this->memberships->owned(
                $owner->id, array_column($data['memberships'], 'tenant_id')
            ), 403);

            return $this->memberships->add($data, $data['memberships']);
        }

        $this->tenantAccess->ensureCallerCanAccessTenant($data['tenant_id']);
        if (! auth('owner')->check()) {
            abort_unless($this->tenantAccess->selectedTenantId(request()) === $data['tenant_id'], 403);
        }

        return $this->memberships->add($data, [$data]);
    }

    public function find(
        $id,
        $resource = true,
        $request = null
    ) {
        if (! $request) {
            $request = request();
        }

        $tenantId = $this->tenantAccess->selectedTenantId($request);

        if (! $tenantId) {
            throw ValidationException::withMessages([
                'tenant_id' => [
                    'No business selected.',
                ],
            ]);
        }

        $this->tenantAccess->ensureCallerCanAccessTenant($tenantId);

        $user = $this->tenantAccess->ensureUserBelongsToTenant(
            $id,
            $tenantId
        );

        $user->load([
            'tenants' => fn ($query) => $query->where('tenants.id', $tenantId)->with('business'),
            'tenantUsers' => fn ($query) => $query->where('tenant_id', $tenantId)->with('role.permissions'),
        ]);

        return $resource
            ? new UserResource($user)
            : $user;
    }

    public function update($id, $data)
    {
        return DB::connection('central')->transaction(function () use ($id, $data) {

            $request = request();

            $tenantId = $this->tenantAccess->selectedTenantId($request);

            if (! $tenantId) {
                throw ValidationException::withMessages([
                    'tenant_id' => [
                        'No business selected.',
                    ],
                ]);
            }

            $this->tenantAccess->ensureCallerCanAccessTenant(
                $tenantId
            );

            $user = $this->tenantAccess->ensureUserBelongsToTenant(
                $id,
                $tenantId
            );

            abort_unless($tenantId === $data['tenant_id'], 403);
            if (($data['email'] ?? $user->email) !== $user->email || $data['name'] !== $user->name) {
                throw ValidationException::withMessages(['email' => 'Account details must be changed by the account holder.']);
            }
            $this->memberships->change($user->id, $tenantId, $data);

            return true;
        });
    }

    public function delete($id)
    {
        $tenant = $this->tenantAccess->selectedTenantId(request());

        return $tenant && $this->removeBusiness($id, $tenant);
    }

    public function assignBusiness($userId, array $data)
    {
        $request = request();

        $tenantId = $this->tenantAccess->selectedTenantId(
            $request
        );

        if (! $tenantId) {
            throw ValidationException::withMessages([
                'tenant_id' => [
                    'No business selected.',
                ],
            ]);
        }

        $this->tenantAccess->ensureCallerCanAccessTenant(
            $tenantId
        );

        if (
            isset($data['tenant_id']) &&
            $data['tenant_id'] !== $tenantId
        ) {
            throw ValidationException::withMessages([
                'tenant_id' => [
                    'The selected business does not match the current business.',
                ],
            ]);
        }

        $this->memberships->assignRole($userId, $tenantId, $data, false);

        return true;
    }

    public function updateBusinessAccess($userId, $tenantId, $data)
    {
        $selected = $this->tenantAccess->selectedTenantId(request());
        abort_unless($selected && $selected === $tenantId && $data['tenant_id'] === $selected, 409, 'Business changed. Refresh before continuing.');
        $this->tenantAccess->ensureCallerCanAccessTenant($selected);
        $this->memberships->assignRole($userId, $selected, $data, true);

        return true;
    }

    public function removeBusiness(
        $userId,
        $tenantId
    ) {
        try {

            $request = request();

            $selectedTenantId =
                $this->tenantAccess->selectedTenantId($request);

            if (! $selectedTenantId) {
                return false;
            }

            if ($tenantId !== $selectedTenantId) {
                return false;
            }

            $this->tenantAccess->ensureCallerCanAccessTenant(
                $selectedTenantId
            );

            $user = $this->tenantAccess->ensureUserBelongsToTenant(
                $userId,
                $selectedTenantId
            );

            return $user->tenants()->detach(
                $selectedTenantId
            );
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function getBusinesses($userId)
    {
        $request = request();

        $tenantId = $this->tenantAccess->selectedTenantId(
            $request
        );

        if (! $tenantId) {
            throw ValidationException::withMessages([
                'tenant_id' => [
                    'No business selected.',
                ],
            ]);
        }

        $this->tenantAccess->ensureCallerCanAccessTenant(
            $tenantId
        );

        $user = $this->tenantAccess->ensureUserBelongsToTenant(
            $userId,
            $tenantId
        );

        $user->load([
            'tenants' => fn ($query) => $query->where('tenants.id', $tenantId)->with('business'),
            'tenantUsers' => fn ($query) => $query->where('tenant_id', $tenantId)->with('role.permissions'),
        ]);

        $resource = new UserResource($user);
        if (auth('owner')->check()) {
            $page = $this->memberships->managedAccess(auth('owner')->id(), $user->id);
            $resource->managedAccess = [
                'data' => $page->items(),
                'last_page' => $page->lastPage(),
            ];
        }

        return $resource;
    }
}
