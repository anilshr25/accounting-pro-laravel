<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_users', function (Blueprint $table) {
            $table->string('last_tenant_id')->nullable()->after('email')->index();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('last_tenant_id')->nullable()->after('email')->index();
        });
    }

    public function down(): void
    {
        Schema::table('owner_users', function (Blueprint $table) {
            $table->dropIndex(['last_tenant_id']);
            $table->dropColumn('last_tenant_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_tenant_id']);
            $table->dropColumn('last_tenant_id');
        });
    }
};
