<?php

namespace App\Http\Resources\User;

use App\Helpers\TenantAccessService;
use App\Repositories\StaffMembershipRepository;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public ?array $managedAccess = null;

    public function toArray(Request $request): array
    {
        $tenantId = app(TenantAccessService::class)
            ->selectedTenantId($request);

        $tenant = $this->tenants
            ->firstWhere('id', $tenantId);

        $tenantUser = $this->tenantUsers
            ->firstWhere('tenant_id', $tenantId);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $tenantUser?->role?->name,
            'access_version' => $tenantUser?->role ? StaffMembershipRepository::version($tenantUser) : null,
            'permissions' => $tenantUser?->role?->permissions
                ? $tenantUser->role->permissions->map(function ($permission) {
                    return [
                        'id' => $permission->id,
                        'name' => $permission->name,
                        'type' => $permission->type,
                    ];
                })->values()
                : [],
            'memberships' => $this->when($this->managedAccess !== null, $this->managedAccess),
            'is_active' => (bool) ($tenantUser?->is_active ?? false),

            'business' => [
                'tenant_id' => $tenant?->id,
                'business_id' => $tenant?->business?->id,
                'business_name' => $tenant?->business?->name,
                'is_active' => (bool) ($tenantUser?->is_active ?? false),
            ],
        ];
    }
}
