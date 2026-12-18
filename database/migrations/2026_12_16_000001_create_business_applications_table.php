<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create('business_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('owner_users');
            $table->string('name');
            $table->string('email');
            $table->string('phone', 10)->nullable();
            $table->string('pan_no', 50)->nullable();
            $table->string('address')->nullable();
            $table->string('reserved_slug')->nullable()->unique();
            $table->string('reserved_email')->nullable()->unique();
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->uuid('tenant_id')->nullable()->unique();
            $table->timestamps();
            $table->index(['status', 'id']);
            $table->index(['owner_user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('business_applications');
    }
};
