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
            $table->string('failure_code', 40)->nullable();
        });
        $db = DB::connection('central');
        $db->table('business_applications')->where('status', 'pending')
            ->whereIn('owner_user_id', $db->table('owner_users')->whereNotNull('deleted_at')->select('id'))
            ->update(['status' => 'cancelled', 'closed_at' => now(), 'updated_at' => now(),
                'reserved_slug' => null, 'reserved_email' => null]);
    }

    public function down(): void
    {
        DB::connection('central')->table('business_applications')->where('status', 'cancelled')->update(['status' => 'closed']);
        Schema::connection('central')->table('business_applications', fn (Blueprint $table) => $table->dropColumn('failure_code'));
    }
};
