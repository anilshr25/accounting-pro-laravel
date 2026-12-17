<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('business_applications', function (Blueprint $table) {
            // Direct portal creations have no requesting owner.
            $table->unsignedBigInteger('owner_user_id')->nullable()->change();
            $table->string('requested_status', 16)->default('active');
            $table->boolean('existing_tenant')->default(false);
            $table->string('rejection_reason', 500)->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->json('archived_tenant')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->index(['owner_user_id', 'read_at', 'id'], 'business_review_inbox');
        });
    }

    public function down(): void
    {
        // Rolling back with live portal requests or archived tenant data would discard history.
        if (DB::connection('central')->table('business_applications')->whereNull('owner_user_id')
            ->orWhereNotNull('archived_tenant')->orWhereNotNull('rejection_reason')->orWhereNotNull('closed_at')->exists()) {
            throw new RuntimeException('Preserve business review history before rolling back.');
        }
        Schema::connection('central')->table('business_applications', function (Blueprint $table) {
            $table->dropIndex('business_review_inbox');
            $table->dropColumn(['requested_status', 'existing_tenant', 'rejection_reason', 'closed_by', 'closed_at', 'failed_at', 'archived_tenant', 'read_at']);
            $table->unsignedBigInteger('owner_user_id')->nullable(false)->change();
        });
    }
};
