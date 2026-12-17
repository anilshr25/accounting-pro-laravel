<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->table('businesses', function (Blueprint $table) {
            $table->string('tenant_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        $hasPendingBusinesses = DB::connection('central')
            ->table('businesses')
            ->whereNull('tenant_id')
            ->exists();

        if ($hasPendingBusinesses) {
            throw new RuntimeException('Cannot rollback while pending businesses exist.');
        }

        Schema::connection('central')->table('businesses', function (Blueprint $table) {
            $table->string('tenant_id')->nullable(false)->change();
        });
    }
};
