<?php

namespace App\Repositories;

use App\Models\Role\Role;
use App\Models\TenantUser\TenantUser;
use App\Models\User\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffMembershipRepository
{
    private function activeRole(int $user, string $tenant): Builder
    {
        return DB::connection('central')->table('tenant_user as membership')
            ->join('businesses as b', 'b.tenant_id', '=', 'membership.tenant_id')
            ->join('roles as role', 'role.id', '=', 'membership.role_id')
            ->whereColumn('role.tenant_id', 'membership.tenant_id')
            ->where('membership.tenant_id', $tenant)->where('membership.user_id', $user)
            ->where('membership.is_active', true)->where('b.status', 'active')->whereNull('b.deleted_at');
    }

    public function permits(int $user, string $tenant, string $name, string $type): bool
    {
        return $this->activeRole($user, $tenant)
            ->join('role_permissions as rp', 'rp.role_id', '=', 'role.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.name', $name)->where('p.type', $type)->exists();
    }

    public function currentAccess(int $user, string $tenant, bool $owner): array
    {
        $permissions = [];
        if ($owner) {
            abort_unless($this->owned($user, [$tenant]), 403);
        } else {
            $rows = $this->activeRole($user, $tenant)
                ->leftJoin('role_permissions as rp', 'rp.role_id', '=', 'role.id')
                ->leftJoin('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->get(['p.name', 'p.type']);
            abort_if($rows->isEmpty(), 403);
            $permissions = $rows->filter(fn ($row) => $row->name && $row->type)
                ->map(fn ($row) => $row->name.'.'.$row->type)->unique()->values()->all();
        }

        return ['owner' => $owner, 'tenant_id' => $tenant, 'permissions' => $permissions];
    }

    public function visibleRoles(?string $tenant)
    {
        return Role::query()->where('guard_name', 'web')
            ->when($tenant !== null, fn ($query) => $query->where('tenant_id', $tenant));
    }

    public function managedAccess(int $owner, int $user)
    {
        return DB::connection('central')->table('tenant_user as membership')
            ->join('businesses as b', 'b.tenant_id', '=', 'membership.tenant_id')
            ->join('business_owners as bo', 'bo.business_id', '=', 'b.id')
            ->join('roles as role', 'role.id', '=', 'membership.role_id')
            ->whereColumn('role.tenant_id', 'b.tenant_id')
            ->where('bo.owner_user_id', $owner)->where('membership.user_id', $user)
            ->whereNull('b.deleted_at')->where('b.status', 'active')
            ->select('b.name', 'b.tenant_id', 'role.name as role', 'membership.is_active')
            ->orderBy('b.id')->paginate(20);
    }

    public function owned(int $owner, array $ids): bool
    {
        return DB::connection('central')->table('business_owners as bo')
            ->join('businesses as b', 'b.id', '=', 'bo.business_id')
            ->where('bo.owner_user_id', $owner)->where('b.status', 'active')
            ->whereNull('b.deleted_at')->whereIn('b.tenant_id', $ids)->count() === count($ids);
    }

    public function add(array $data, array $memberships): User
    {
        return DB::connection('central')->transaction(function () use ($data, $memberships) {
            if ($data['existing'] ?? false) {
                $user = User::where('email', $data['email'])->where('is_active', true)->lockForUpdate()->first();
                if (! $user) {
                    throw ValidationException::withMessages(['email' => 'No active staff account found.']);
                }
            } else {
                $user = User::create(['name' => $data['name'], 'email' => $data['email'],
                    'password' => $data['password'], 'is_active' => true]);
            }

            $ids = array_column($memberships, 'tenant_id');
            if (TenantUser::where('user_id', $user->id)->whereIn('tenant_id', $ids)->exists()) {
                throw ValidationException::withMessages(['memberships' => 'Already assigned to a selected business. Edit that membership instead.']);
            }
            $roles = Role::whereIn('tenant_id', $ids)->where('guard_name', 'web')
                ->whereIn('name', array_column($memberships, 'role'))->get()->keyBy('tenant_id');
            $rows = [];
            foreach ($memberships as $membership) {
                $tenant = $membership['tenant_id'];
                $role = $roles->get($tenant);
                if (! $role || $role->name !== $membership['role']) {
                    $role = Role::firstOrCreate(['tenant_id' => $tenant, 'name' => $membership['role'], 'guard_name' => 'web']);
                }
                $role = $this->personalize($role, $user->id, $data['permission_ids'] ?? null);
                $rows[] = ['tenant_id' => $tenant, 'user_id' => $user->id, 'role_id' => $role->id,
                    'is_active' => $data['is_active'] ?? true, 'created_at' => now(), 'updated_at' => now()];
            }
            TenantUser::insert($rows);

            return $user;
        });
    }

    private function personalize(Role $role, int $user, ?array $permissions): Role
    {
        if ($permissions === null) {
            return $role;
        }
        $personal = Role::firstOrCreate(['tenant_id' => $role->tenant_id, 'name' => $role->name,
            'guard_name' => 'member-'.$user]);
        $personal->permissions()->sync(array_unique($permissions));

        return $personal;
    }

    public function assignRole(int $user, string $tenant, array $data, bool $editing): void
    {
        DB::connection('central')->transaction(function () use ($user, $tenant, $data, $editing) {
            User::where('is_active', true)->lockForUpdate()->findOrFail($user);
            $query = TenantUser::where('tenant_id', $tenant)->where('user_id', $user);
            $membership = (clone $query)->lockForUpdate()->first();
            abort_if(! $editing && $membership, 409, 'Already assigned. Edit the existing membership instead.');
            $role = Role::where('guard_name', 'web')->where('tenant_id', $tenant)->findOrFail($data['role_id']);
            if (! $editing) {
                TenantUser::create(['tenant_id' => $tenant, 'user_id' => $user, 'role_id' => $role->id, 'is_active' => $data['is_active'] ?? true]);

                return;
            }
            abort_unless($membership && hash_equals(self::version($membership), $data['access_version'] ?? ''), 409,
                'Access changed. Reload the staff member before saving.');
            $query->update(['role_id' => $role->id, 'is_active' => $data['is_active'] ?? $membership->is_active]);
        });
    }

    public static function version(TenantUser $membership): string
    {
        $role = $membership->role;

        return hash('sha256', json_encode([
            $membership->tenant_id, $membership->user_id, $membership->is_active,
            $role->id, $role->name, $role->permissions->pluck('id')->sort()->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    public function change(int $user, string $tenant, array $data): void
    {
        $query = TenantUser::where('user_id', $user)->where('tenant_id', $tenant);
        $membership = (clone $query)->lockForUpdate()->firstOrFail();
        $role = Role::where('tenant_id', $tenant)->lockForUpdate()->findOrFail($membership->role_id);
        $membership->setRelation('role', $role);
        abort_unless(hash_equals(self::version($membership), $data['access_version'] ?? ''), 409,
            'Access changed. Reload the staff member before saving.');
        if (isset($data['expected_role']) && $role->name !== $data['expected_role']) {
            abort(409, 'This role changed. Reload the staff member before saving.');
        }
        if ($role->name !== $data['role']) {
            $role = Role::firstOrCreate(['tenant_id' => $tenant, 'name' => $data['role'], 'guard_name' => 'web']);
        }
        $role = $this->personalize($role, $user, $data['permission_ids'] ?? null);
        $query->update(['role_id' => $role->id, 'is_active' => $data['is_active'] ?? $membership->is_active]);
    }
}
