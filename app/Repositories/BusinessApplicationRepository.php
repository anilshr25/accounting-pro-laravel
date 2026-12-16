<?php

namespace App\Repositories;

use App\Models\Business\Business;
use App\Models\OwnerUser\OwnerUser;
use App\Models\Tenant\Tenant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BusinessApplicationRepository
{
    private function requests(): Builder
    {
        return DB::connection('central')->table('business_applications');
    }

    public function ownedBusiness(int $owner, int $id): Business
    {
        return Business::with('tenant')->where('status', 'active')
            ->whereHas('owners', fn ($query) => $query->where('owner_users.id', $owner))
            ->findOrFail($id);
    }

    public function page(?int $ownerId, bool $history = false, bool $unread = false)
    {
        return $this->requests()
            ->leftJoin('owner_users as owners', 'owners.id', '=', 'business_applications.owner_user_id')
            ->select('business_applications.*', 'owners.email as owner_email', 'owners.is_active as owner_active', 'owners.deleted_at as owner_deleted_at')
            ->when($ownerId !== null && $unread, fn ($q) => $this->unread($q))
            ->when($ownerId !== null, fn ($q) => $q->where('owner_user_id', $ownerId),
                fn ($q) => $q->whereIn('business_applications.status', $history ? ['approved', 'rejected', 'closed', 'cancelled'] : ['pending', 'queued', 'processing', 'failed']))
            ->orderByDesc('business_applications.id')->paginate(20);
    }

    private function unread(Builder $query): Builder
    {
        return $query->whereNull('business_applications.read_at')
            ->where(function (Builder $q) {
                $q->whereIn('business_applications.status', ['rejected', 'failed', 'closed'])
                    ->orWhere(function (Builder $approved) {
                        $approved->where('business_applications.status', 'approved')
                            ->whereExists(function (Builder $access) {
                                $access->selectRaw('1')->from('businesses as b')
                                    ->join('business_owners as bo', 'bo.business_id', '=', 'b.id')
                                    ->whereColumn('b.tenant_id', 'business_applications.tenant_id')
                                    ->whereColumn('bo.owner_user_id', 'business_applications.owner_user_id')
                                    ->where('b.status', 'active')->whereNull('b.deleted_at');
                            });
                    });
            });
    }

    public function notifications(int $owner)
    {
        return $this->unread($this->requests())->where('owner_user_id', $owner)
            ->orderByDesc('id')->limit(20)->get(['id', 'name', 'status', 'rejection_reason']);
    }

    public function reviewerEmail(?int $id): ?string
    {
        return $id === null ? null : DB::connection('central')->table('admin_users')->where('id', $id)->value('email');
    }

    public function stalled()
    {
        return $this->requests()->whereIn('status', ['queued', 'processing'])
            ->where('updated_at', '<', now()->subMinutes(15))->orderBy('updated_at')->limit(100)->get();
    }

    public function recover(object $row): ?int
    {
        $db = DB::connection('central');

        return $db->transaction(function () use ($db, $row) {
            $current = $this->requests()->where('id', $row->id)->where('status', $row->status)
                ->where('updated_at', $row->updated_at)->where('recovery_count', $row->recovery_count)
                ->lockForUpdate()->first();
            if (! $current) {
                return null;
            }
            // A partially created database cannot safely be provisioned again.
            $partial = ! $row->existing_tenant && $db->table('tenants')->where('id', $row->tenant_id)->exists();
            if ($row->recovery_count >= 2 || $partial) {
                $this->transition($row->id, $row->status, ['status' => 'failed', 'failed_at' => now(), 'failure_code' => $partial ? 'partial_tenant' : 'recovery_exhausted']);

                return null;
            }
            $next = $row->recovery_count + 1;
            $this->transition($row->id, $row->status, ['status' => 'queued', 'recovery_count' => $next]);

            return $next;
        });
    }

    public function submit(array $values): int
    {
        return DB::connection('central')->transaction(function () use ($values) {
            if (isset($values['owner_user_id'])) {
                $this->lockActiveOwner($values['owner_user_id']);
            }
            $id = $this->requests()->insertGetId($values);
            // Recheck after acquiring the unique reservation in case a worker just finished.
            if (! $this->available($values['reserved_slug'], $values['email'])) {
                throw ValidationException::withMessages(['name' => 'Business name or email is in use.']);
            }

            return $id;
        });
    }

    private function lockActiveOwner(int $id): void
    {
        abort_unless(OwnerUser::where('is_active', true)->lockForUpdate()->find($id), 409,
            'This owner is inactive or deleted. Refresh the request before continuing.');
    }

    public function review(int $id, bool $approve, array $changes): bool
    {
        return DB::connection('central')->transaction(function () use ($id, $approve, $changes) {
            if ($approve) {
                $owner = $this->requests()->where('id', $id)->where('status', 'pending')->value('owner_user_id');
                if (! $owner) {
                    return false;
                }
                $this->lockActiveOwner($owner);
            }

            return $this->transition($id, 'pending', $changes);
        }, 3);
    }

    public function transition(int $id, string $from, array $changes, ?int $generation = null): bool
    {
        return $this->requests()->where('id', $id)->where('status', $from)->when($generation !== null, fn ($q) => $q->where('recovery_count', $generation))
            ->update($changes + ['updated_at' => now()]) === 1;
    }

    public function find(int $id): object
    {
        return $this->requests()->where('id', $id)->firstOrFail();
    }

    public function available(string $slug, string $email): bool
    {
        return ! Business::withTrashed()->where('slug', $slug)->orWhere('email', $email)->exists();
    }

    public function acknowledge(int $owner, int $id, string $status): void
    {
        $this->requests()->where('owner_user_id', $owner)->where('id', $id)
            ->where('status', $status)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function close(int $id, int $admin): void
    {
        $db = DB::connection('central');
        $db->transaction(function () use ($db, $id, $admin) {
            $row = $this->requests()->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($row->status === 'failed', 409, 'This request is not failed.');
            $archive = null;
            if (! $row->existing_tenant && $row->tenant_id) {
                $tenant = $db->table('tenants')->where('id', $row->tenant_id)->lockForUpdate()->first();
                if ($tenant) {
                    foreach (['businesses', 'tenant_user', 'roles', 'domains'] as $table) {
                        abort_if($db->table($table)->where('tenant_id', $row->tenant_id)->exists(), 409, 'Tenant is in use. Manual reconciliation required.');
                    }
                    $archive = json_encode($tenant, JSON_THROW_ON_ERROR);
                    // Do not dispatch TenantDeleted: its listener drops the physical database.
                    $db->table('tenants')->where('id', $row->tenant_id)->delete();
                }
            }
            $this->transition($id, 'failed', ['status' => 'closed', 'closed_by' => $admin, 'closer_email' => $this->reviewerEmail($admin),
                'released_tenant_id' => $row->existing_tenant ? $row->tenant_id : null,
                'tenant_id' => $row->existing_tenant ? null : $row->tenant_id, 'closed_at' => now(),
                'reserved_slug' => null, 'reserved_email' => null, 'archived_tenant' => $archive, 'read_at' => null]);
        });
    }

    public function missingRecordCode(ModelNotFoundException $error): string
    {
        return match ($error->getModel()) {
            OwnerUser::class => 'owner_unavailable',
            Tenant::class => 'tenant_unavailable',
            default => 'setup_failed',
        };
    }

    public function provision(object $row): void
    {
        if ($row->owner_user_id) {
            OwnerUser::where('is_active', true)->findOrFail($row->owner_user_id);
        }
        // TenantCreated performs database DDL, which must run outside the central transaction.
        if (! $row->existing_tenant) {
            Tenant::create(['id' => $row->tenant_id, 'tenancy_db_name' => 'tenant_'.$row->tenant_id]);
        }

        DB::connection('central')->transaction(function () use ($row) {
            Tenant::query()->lockForUpdate()->findOrFail($row->tenant_id);
            if ($row->owner_user_id) {
                OwnerUser::where('is_active', true)->lockForUpdate()->findOrFail($row->owner_user_id);
            }
            $business = Business::create([
                'name' => $row->name, 'email' => $row->email, 'slug' => $row->reserved_slug,
                'address' => $row->address, 'phone' => $row->phone, 'pan_no' => $row->pan_no,
                'tenant_id' => $row->tenant_id, 'status' => $row->requested_status,
            ]);
            if ($row->owner_user_id) {
                $business->owners()->attach($row->owner_user_id, ['is_primary' => true]);
            }
            if (! $this->transition($row->id, 'processing', [
                'status' => 'approved', 'reserved_slug' => null, 'reserved_email' => null,
            ], $row->recovery_count)) {
                throw new \RuntimeException('Application state changed during provisioning.');
            }
        });
    }
}
