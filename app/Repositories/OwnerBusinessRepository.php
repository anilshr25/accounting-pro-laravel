<?php

namespace App\Repositories;

use App\Models\Business\Business;
use App\Models\OwnerUser\OwnerUser;
use Illuminate\Support\Facades\DB;

class OwnerBusinessRepository
{
    public function lockAndSync(int $id, array $data): OwnerUser
    {
        $owner = OwnerUser::lockForUpdate()->findOrFail($id);
        $active = (bool) ($data['is_active'] ?? $owner->is_active);
        if ($owner->is_active && ! $active) {
            $this->ensureNotProvisioning($id);
        }
        if (! array_key_exists('business_ids', $data)) {
            if ($active !== $owner->is_active) {
                $ids = $this->currentIds($owner);
                $this->sync($owner, $ids, $ids, $active);
            }

            return $owner;
        }
        $current = $this->currentIds($owner);
        $expected = array_map('intval', $data['expected_business_ids'] ?? []);
        sort($expected);
        abort_unless(isset($data['expected_business_ids']) && $current === $expected, 409,
            'Business access changed. Reopen this owner before saving.');
        $this->sync($owner, $current, array_map('intval', $data['business_ids']), $active);

        return $owner;
    }

    public function create(array $data, array $ids): OwnerUser
    {
        $owner = OwnerUser::create($data);
        $this->sync($owner, [], array_map('intval', $ids));

        return $owner->load('businesses');
    }

    public function delete(int $id): bool
    {
        return DB::connection('central')->transaction(function () use ($id) {
            $owner = OwnerUser::lockForUpdate()->findOrFail($id);
            $this->ensureNotProvisioning($id);
            $this->sync($owner, $this->currentIds($owner), []);
            $admin = auth('admin')->id();
            $db = DB::connection('central');
            $db->table('business_applications')->where('owner_user_id', $id)->where('status', 'pending')
                ->update(['status' => 'cancelled', 'reserved_slug' => null, 'reserved_email' => null,
                    'closed_at' => now(), 'updated_at' => now(), 'closed_by' => $admin,
                    'closer_email' => $admin ? $db->table('admin_users')->where('id', $admin)->value('email') : null]);

            return (bool) $owner->delete();
        }, 3);
    }

    private function ensureNotProvisioning(int $id): void
    {
        abort_if(DB::connection('central')->table('business_applications')->where('owner_user_id', $id)
            ->whereIn('status', ['queued', 'processing'])->lockForUpdate()->first(['id']), 409,
            'Business setup is in progress. Wait for it to finish before disabling or deleting this owner.');
    }

    private function currentIds(OwnerUser $owner): array
    {
        return $owner->businesses()->orderBy('businesses.id')->pluck('businesses.id')
            ->map(fn ($id) => (int) $id)->all();
    }

    private function sync(OwnerUser $owner, array $current, array $ids, ?bool $active = null): void
    {
        $removed = array_diff($current, $ids);
        $added = array_diff($ids, $current);
        $active ??= $owner->is_active;
        abort_if(! $active && $added, 409, 'Activate this owner before assigning a business.');
        $changed = array_merge($added, $active !== $owner->is_active ? $current : $removed);
        if (! $changed) {
            return;
        }

        // Serialize changes per business, even when two different owners are being edited.
        $locked = Business::whereIn('id', $changed)->orderBy('id')->lockForUpdate()->pluck('id');
        abort_unless($locked->count() === count($changed), 409, 'Business no longer available.');
        $db = DB::connection('central');
        $others = $db->table('business_owners as bo')
            ->join('owner_users as o', 'o.id', '=', 'bo.owner_user_id')
            ->whereIn('bo.business_id', $changed)->whereNull('o.deleted_at')
            ->where('bo.owner_user_id', '<>', $owner->id)
            ->orderBy('bo.business_id')->orderByDesc('o.is_active')->orderByDesc('bo.is_primary')->orderBy('bo.owner_user_id')
            ->lockForUpdate()->get(['bo.business_id', 'bo.owner_user_id', 'bo.is_primary', 'o.is_active'])->groupBy('business_id');
        $attach = [];
        foreach ($changed as $businessId) {
            $remaining = $others->get($businessId, collect());
            $adding = in_array($businessId, $added, true);
            $eligible = $remaining->where('is_active', true);
            $reactivating = $active && ! $owner->is_active && ! $adding && ! in_array($businessId, $removed, true);
            abort_if(! $adding && ! $reactivating && $eligible->isEmpty(), 409,
                'Assign another active owner before removing or disabling the last active owner of this business.');
            if ($adding) {
                $attach[$businessId] = ['is_primary' => $eligible->isEmpty()];
            }
            $validPrimary = $eligible->where('is_primary', true)->count() === 1 && $remaining->where('is_primary', true)->count() === 1;
            if ($reactivating || ($remaining->isNotEmpty() && ! $validPrimary)) {
                $db->table('business_owners')->where('business_id', $businessId)->update(['is_primary' => false]);
                if ($eligible->isNotEmpty() || $reactivating) {
                    $primary = $eligible->first()->owner_user_id ?? $owner->id;
                    $db->table('business_owners')->where('business_id', $businessId)
                        ->where('owner_user_id', $primary)->update(['is_primary' => true]);
                }
            }
        }
        if ($removed) {
            $owner->businesses()->detach($removed);
        }
        if ($attach) {
            $owner->businesses()->attach($attach);
        }
    }
}
