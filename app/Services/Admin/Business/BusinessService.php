<?php

namespace App\Services\Admin\Business;

use App\Http\Resources\Admin\Business\BusinessResource;
use App\Models\Business\Business;
use App\Models\Tenant\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BusinessService
{
    protected $business;

    public function __construct(Business $business)
    {
        $this->business = $business;
    }

    public function paginate($request, $limit = 25)
    {
        $business = $this->business
            ->with('owners')
            ->when($request->filled('name'), function ($query) use ($request) {
                $query->where('name', 'like', '%' . $request->name . '%');
            })
            ->when($request->filled('email'), function ($query) use ($request) {
                $query->where('email', $request->email);
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->latest('id')
            ->paginate($request->limit ?? $limit);

        return BusinessResource::collection($business);
    }

    public function paginateOwned($request, $limit = 25)
    {
        $ownerId = auth('owner')->id();

        $business = $this->business
            ->with('owners')
            ->whereHas('owners', function ($q) use ($ownerId) {
                $q->where('owner_users.id', $ownerId);
            })
            ->when($request->filled('name'), function ($query) use ($request) {
                $query->where('name', 'like', '%' . $request->name . '%');
            })
            ->when($request->filled('email'), function ($query) use ($request) {
                $query->where('email', $request->email);
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->latest('id')
            ->paginate($request->limit ?? $limit);

        return BusinessResource::collection($business);
    }

    public function search($request, $limit = 10)
    {
        $business = $this->business
            ->when($request->filled('name'), function ($query) use ($request) {
                $query->where('name', 'like', '%' . $request->name . '%');
            })
            ->when($request->filled('email'), function ($query) use ($request) {
                $query->where('email', $request->email);
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get();

        return BusinessResource::collection($business);
    }

    public function validateForCreate(array $data): ?string
    {
        $slug = Str::slug($data['name']);

        if ($this->business->where('slug', $slug)->exists()) {
            return 'Business with this name already exists.';
        }

        if (! empty($data['tenant_id'])) {
            $tenant = Tenant::find($data['tenant_id']);

            if (! $tenant) {
                return 'Selected tenant does not exist.';
            }

            if ($this->business->where('tenant_id', $tenant->id)->exists()) {
                return 'Selected tenant is already assigned to a business.';
            }
        }

        return null;
    }

    public function store($data)
    {
        return $this->storeActive($data);
    }

    public function storePending($data, int $ownerId)
    {
        return DB::transaction(function () use ($data, $ownerId) {
            $slug = Str::slug($data['name']);

            if ($this->business->where('slug', $slug)->exists()) {
                return false;
            }

            if (! empty($data['email']) && $this->business->where('email', $data['email'])->exists()) {
                return false;
            }

            $business = $this->business->create([
                'name' => $data['name'],
                'slug' => $slug,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'pan_no' => $data['pan_no'] ?? null,
                'address' => $data['address'] ?? null,
                'status' => 'pending',
                'tenant_id' => null,
            ]);

            $this->syncOwners(
                $business,
                $this->resolveOwnerIdsForStore($data, $ownerId)
            );

            return $business->load([
                'tenant',
                'owners',
            ]);
        });
    }

    protected function storeActive($data)
    {
        return DB::transaction(function () use ($data) {
            $slug = Str::slug($data['name']);

            if ($this->business->where('slug', $slug)->exists()) {
                return false;
            }

            if (! empty($data['tenant_id'])) {
                $tenant = Tenant::find($data['tenant_id']);
                if (! $tenant) {
                    return false;
                }
                if ($this->business->where('tenant_id', $tenant->id)->exists()) {
                    return false;
                }
            } else {
                $tenantId = (string) Str::uuid();
                $tenant = Tenant::create([
                    'id' => $tenantId,
                    'tenancy_db_name' => 'tenant_' . $tenantId . '_' . $slug,
                ]);
            }

            $business = $this->business->create([
                'name' => $data['name'],
                'slug' => $slug,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'pan_no' => $data['pan_no'] ?? null,
                'address' => $data['address'] ?? null,
                'status' => 'active',
                'tenant_id' => $tenant->id,
            ]);

            $this->syncOwners(
                $business,
                $this->resolveOwnerIdsForStore($data)
            );

            return $business->load([
                'tenant',
                'owners',
            ]);
        });
    }

    public function approve($id)
    {
        return DB::transaction(function () use ($id) {
            $business = $this->business
                ->where('status', 'pending')
                ->find($id);

            if (! $business) {
                return false;
            }

            $tenantId = $business->tenant_id;

            if (! $tenantId) {
                $tenantId = (string) Str::uuid();
                Tenant::create([
                    'id' => $tenantId,
                    'tenancy_db_name' => 'tenant_' . $tenantId . '_' . $business->slug,
                ]);
            }

            $business->update([
                'status' => 'active',
                'tenant_id' => $tenantId,
            ]);

            return $business->load([
                'tenant',
                'owners',
            ]);
        });
    }

    public function reject($id)
    {
        try {
            $business = $this->business
                ->where('status', 'pending')
                ->find($id);

            if (! $business) {
                return false;
            }

            return $business->forceDelete();
        } catch (\Exception $ex) {
            report($ex);
            return false;
        }
    }

    protected function syncOwners($business, array $ownerIds): void
    {
        if (empty($ownerIds)) {
            return;
        }

        $ownerData = [];
        foreach (array_values(array_unique($ownerIds)) as $index => $ownerId) {
            $ownerData[$ownerId] = ['is_primary' => $index === 0];
        }

        $business->owners()->sync($ownerData);
    }

    protected function resolveOwnerIdsForStore(array $data, ?int $ownerId = null): array
    {
        $actingOwner = auth('owner')->user();
        $actingAdmin = auth('admin')->user();
        $actingOwnerId = $ownerId
            ?? ($actingOwner && ! $actingAdmin ? (int) $actingOwner->id : null);

        if ($actingOwnerId) {
            $ids = [(int) $actingOwnerId];
            if (! empty($data['owner_user_ids']) && is_array($data['owner_user_ids'])) {
                $ids = array_merge($ids, array_map('intval', $data['owner_user_ids']));
            }
            return array_values(array_unique($ids));
        }

        if (! empty($data['owner_user_ids']) && is_array($data['owner_user_ids'])) {
            return array_values(array_unique(array_map('intval', $data['owner_user_ids'])));
        }

        return [];
    }

    public function find($id, $resource = false)
    {
        $business = $this->business
            ->with([
                'tenant',
                'owners',
            ])
            ->find($id);

        if (!$business) {
            return null;
        }

        return $resource
            ? new BusinessResource($business)
            : $business;
    }

    public function ownedBy($businessId, int $ownerId): bool
    {
        return $this->business
            ->where('id', $businessId)
            ->whereHas('owners', function ($q) use ($ownerId) {
                $q->where('owner_users.id', $ownerId);
            })
            ->exists();
    }

    public function update($id, $data)
    {
        try {
            return DB::transaction(function () use ($id, $data) {

                $business = $this->find($id);

                if (! $business) {
                    return false;
                }

                $actingOwner = auth('owner')->user();
                $actingAdmin = auth('admin')->user();
                if ($actingOwner && ! $actingAdmin) {
                    $owns = $business->owners()->where('owner_users.id', $actingOwner->id)->exists();
                    if (! $owns) {
                        return false;
                    }
                    unset($data['status'], $data['tenant_id']);
                }

                $business->update([
                    'name' => $data['name'],
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'pan_no' => $data['pan_no'] ?? null,
                    'address' => $data['address'] ?? null,
                    'status' => $data['status'] ?? $business->status,
                ]);

                if (array_key_exists('owner_user_ids', $data)) {
                    $ownerIds = array_map('intval', $data['owner_user_ids'] ?? []);
                    if ($actingOwner && ! $actingAdmin) {
                        $ownerIds[] = (int) $actingOwner->id;
                    }
                    $ownerData = [];
                    foreach (array_values(array_unique($ownerIds)) as $index => $ownerId) {
                        $ownerData[$ownerId] = ['is_primary' => $index === 0];
                    }
                    $business->owners()->sync($ownerData);
                }

                return $business->load([
                    'tenant',
                    'owners',
                ]);
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $business = $this->find($id);

            if (!$business) {
                return false;
            }

            $actingOwner = auth('owner')->user();
            $actingAdmin = auth('admin')->user();
            if ($actingOwner && ! $actingAdmin) {
                $owns = $business->owners()->where('owner_users.id', $actingOwner->id)->exists();
                if (! $owns) {
                    return false;
                }
            }

            return $business->delete();
        } catch (\Exception $ex) {
            report($ex);

            return false;
        }
    }

    public function accessibleBusinesses($request, $limit = 25)
    {
        $ownerId = null;

        if (auth('owner')->check()) {
            $ownerId = auth('owner')->id();
        } elseif ($request->user()) {
            $sanctumUser = $request->user();

            if ($sanctumUser instanceof \App\Models\OwnerUser\OwnerUser) {
                $ownerId = $sanctumUser->id;
            }
        }

        if ($ownerId) {

            $businesses = $this->business
                ->whereHas('owners', function ($query) use ($ownerId) {
                    $query->where('owner_users.id', $ownerId);
                })
                ->with('tenant')
                ->when(! $request->filled('status'), function ($query) {
                    $query->where('businesses.status', 'active');
                })
                ->when($request->filled('name'), function ($query) use ($request) {
                    $query->where(
                        'businesses.name',
                        'like',
                        '%' . $request->name . '%'
                    );
                })
                ->when($request->filled('email'), function ($query) use ($request) {
                    $query->where(
                        'businesses.email',
                        $request->email
                    );
                })
                ->when($request->filled('status'), function ($query) use ($request) {
                    $query->where(
                        'businesses.status',
                        $request->status
                    );
                })
                ->latest('businesses.id')
                ->paginate(
                    $request->integer('limit', $limit)
                );

            return BusinessResource::collection($businesses);
        }

        $userId = null;

        if (auth('user')->check()) {
            $userId = auth('user')->id();
        } elseif ($request->user()) {
            $sanctumUser = $request->user();
            if ($sanctumUser instanceof \App\Models\User\User) {
                $userId = $sanctumUser->id;
            }
        }

        if ($userId) {

            $businesses = $this->business
                ->join(
                    'tenants',
                    'businesses.tenant_id',
                    '=',
                    'tenants.id'
                )
                ->join(
                    'tenant_user',
                    'tenants.id',
                    '=',
                    'tenant_user.tenant_id'
                )
                ->where('tenant_user.user_id', $userId)
                ->where('tenant_user.is_active', true)
                ->select('businesses.*')
                ->when(! $request->filled('status'), function ($query) {
                    $query->where('businesses.status', 'active');
                })
                ->when($request->filled('name'), function ($query) use ($request) {
                    $query->where(
                        'businesses.name',
                        'like',
                        '%' . $request->name . '%'
                    );
                })
                ->when($request->filled('email'), function ($query) use ($request) {
                    $query->where(
                        'businesses.email',
                        $request->email
                    );
                })
                ->when($request->filled('status'), function ($query) use ($request) {
                    $query->where(
                        'businesses.status',
                        $request->status
                    );
                })
                ->latest('businesses.id')
                ->paginate(
                    $request->integer('limit', $limit)
                );

            return BusinessResource::collection($businesses);
        }

        return response()->json([
            'status' => 'UNAUTHORIZED',
            'message' => 'Authentication required.',
        ], 401);
    }
}
