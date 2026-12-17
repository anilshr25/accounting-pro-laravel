<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rows = [];
        foreach ([
            'report' => ['view'],
            'ledger' => ['view', 'adjust'],
            'daybook' => ['view', 'create', 'update', 'delete'],
            'attendance' => ['view', 'create', 'update', 'delete'],
            'payroll' => ['view'],
        ] as $name => $actions) {
            foreach ($actions as $type) {
                $rows[] = ['name' => $name, 'type' => $type, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()];
            }
        }

        DB::connection('central')->table('permissions')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        // These permission names may predate this migration or have live role assignments.
    }
};
