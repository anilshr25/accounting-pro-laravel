<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('business_applications', function (Blueprint $table) {
            $table->string('reviewer_email')->nullable();
            $table->string('closer_email')->nullable();
            $table->string('released_tenant_id')->nullable();
            $table->unsignedTinyInteger('recovery_count')->default(0);
            $table->index(['status', 'updated_at'], 'business_review_stalled');
        });
        $db = DB::connection('central');
        $db->table('business_applications')->where('status', 'closed')->where('existing_tenant', true)
            ->whereNotNull('tenant_id')->update(['released_tenant_id' => DB::raw('tenant_id'), 'tenant_id' => null]);

        // Repair missing or multiple primaries without adding or removing access.
        $db->table('business_owners as bo')->join('owner_users as o', 'o.id', '=', 'bo.owner_user_id')
            ->whereNull('o.deleted_at')->select('bo.business_id')->groupBy('bo.business_id')
            ->havingRaw('SUM(CASE WHEN bo.is_primary = true THEN 1 ELSE 0 END) <> 1')
            ->chunkById(200, function ($rows) use ($db) {
                $db->transaction(function () use ($rows, $db) {
                    $ids = $rows->pluck('business_id');
                    $db->table('businesses')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                    $owners = $db->table('business_owners as bo')->join('owner_users as o', 'o.id', '=', 'bo.owner_user_id')
                        ->whereIn('bo.business_id', $ids)->whereNull('o.deleted_at')
                        ->orderByDesc('bo.is_primary')->orderByDesc('o.is_active')->orderBy('bo.owner_user_id')
                        ->lockForUpdate()->get(['bo.business_id', 'bo.owner_user_id'])->groupBy('business_id');
                    foreach ($owners as $id => $group) {
                        $db->table('business_owners')->where('business_id', $id)->update(['is_primary' => false]);
                        $db->table('business_owners')->where('business_id', $id)->where('owner_user_id', $group->first()->owner_user_id)->update(['is_primary' => true]);
                    }
                }, 3);
            }, 'bo.business_id', 'business_id');
    }

    public function down(): void
    {
        if (DB::connection('central')->table('business_applications')->whereNotNull('reviewer_email')
            ->orWhereNotNull('closer_email')->orWhereNotNull('released_tenant_id')->orWhere('recovery_count', '>', 0)->exists()) {
            throw new RuntimeException('Preserve approval and recovery history before rolling back.');
        }
        Schema::connection('central')->table('business_applications', function (Blueprint $table) {
            $table->dropIndex('business_review_stalled');
            $table->dropColumn(['reviewer_email', 'closer_email', 'released_tenant_id', 'recovery_count']);
        });
    }
};
