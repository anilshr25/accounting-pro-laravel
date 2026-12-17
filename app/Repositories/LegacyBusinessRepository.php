<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class LegacyBusinessRepository
{
    public function discover(?string $domain = null): array
    {
        $db = DB::connection('central');
        $rows = [];
        $tenants = $db->table('tenants as t')->useWritePdo()
            ->leftJoin('businesses as b', 'b.tenant_id', '=', 't.id')
            ->leftJoin('domains as d', 'd.tenant_id', '=', 't.id')
            ->when($domain !== null, fn ($query) => $query->where('d.domain', $domain))
            ->whereNull('b.id')->orderBy('t.id')
            ->get(['t.id', 't.owner_user_id', 't.data', 'd.domain']);
        foreach ($tenants->groupBy('id') as $matches) {
            $tenant = $matches->first();
            $domain = $matches->count() === 1 ? $tenant->domain : null;
            $owner = $this->legacyOwner($tenant);
            $rows[] = [
                'tenant_id' => $tenant->id,
                'domain' => $domain,
                'owner_user_id' => $owner,
                'name' => Str::headline(Str::before((string) $domain, '.')),
                'email' => '',
                'status' => 'inactive',
            ];
        }

        return $rows;
    }

    private function legacyOwner(object $tenant): ?int
    {
        $data = json_decode($tenant->data ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $owner = null;
        foreach ([$tenant->owner_user_id, $data['owner_user_id'] ?? null] as $id) {
            if ($id === null) {
                continue;
            }
            if ((! is_int($id) && ! is_string($id)) || (int) $id < 1 || (string) (int) $id !== (string) $id || ($owner !== null && $owner !== (int) $id)) {
                return null;
            }
            $owner = (int) $id;
        }

        return $owner;
    }

    /** Import reviewed existing tenants without triggering tenant provisioning events. */
    public function link(array $rows, bool $apply): int
    {
        $db = DB::connection('central');

        return $db->transaction(function () use ($db, $rows, $apply) {
            $reviews = $db->getSchemaBuilder()->hasTable('business_applications');
            $count = 0;
            foreach ($rows as $i => $row) {
                $fail = static function (string $reason) use ($i): never {
                    throw new RuntimeException('Row '.($i + 1).' — '.$reason);
                };
                $tenant = $db->table('tenants')->where('id', $row['tenant_id'])->lockForUpdate()->first();
                if (! $tenant || $tenant->id !== $row['tenant_id'] ||
                    ! $db->table('domains')->where('tenant_id', $tenant->id)->where('domain', $row['domain'])->lockForUpdate()->first()) {
                    $fail('tenant or domain mismatch');
                }
                if ($this->legacyOwner($tenant) !== (int) $row['owner_user_id']) {
                    $fail('missing or conflicting owner evidence');
                }
                $owner = $row['login_owner_id'] ?? $row['owner_user_id'];
                if (! $db->table('owner_users')->where('id', $owner)->whereNull('deleted_at')->where('is_active', true)->lockForUpdate()->first()) {
                    $fail('owner unavailable');
                }
                $business = $db->table('businesses')->where('tenant_id', $tenant->id)->lockForUpdate()->first();
                if ($business) {
                    if ($business->deleted_at || $business->name !== $row['name'] || $business->email !== $row['email'] || $business->status !== $row['status'] ||
                        ! $db->table('business_owners')->where('business_id', $business->id)->where('owner_user_id', $owner)->where('is_primary', true)->lockForUpdate()->first()) {
                        $fail('existing business or primary owner differs');
                    }

                    continue;
                }
                $slug = Str::slug($row['name']);
                if ($reviews && $db->table('business_applications')->where('tenant_id', $tenant->id)
                    ->orWhere('reserved_email', $row['email'])->orWhere('reserved_slug', $slug)->lockForUpdate()->first()) {
                    $fail('tenant reserved for business review');
                }
                if ($slug === '' || $db->table('businesses')->where('email', $row['email'])->orWhere('slug', $slug)->orWhere('name', $row['name'])->exists()) {
                    $fail('business details conflict');
                }
                $count++;
                if (! $apply) {
                    continue;
                }
                $times = ['created_at' => now(), 'updated_at' => now()];
                $id = $db->table('businesses')->insertGetId([
                    'tenant_id' => $tenant->id, 'name' => $row['name'], 'slug' => $slug,
                    'email' => $row['email'], 'status' => $row['status'],
                ] + $times);
                $db->table('business_owners')->insert([
                    'business_id' => $id, 'owner_user_id' => $owner, 'is_primary' => true,
                ] + $times);
            }

            return $count;
        });
    }
}
