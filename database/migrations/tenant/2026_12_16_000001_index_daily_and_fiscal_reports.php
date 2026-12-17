<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'daybooks' => ['daily_entries' => ['date']],
        'payments' => ['daily_payments' => ['date', 'deleted_at', 'payment_method']],
        'ledgers' => [
            'daily_ledger' => ['date', 'deleted_at', 'id', 'miti'],
            'fiscal_ledger' => ['deleted_at', 'miti'],
        ],
        'credits' => ['daily_credits' => ['date']],
        'balances' => ['daily_balances' => ['date']],
        'cheques' => ['daily_cheques' => ['date']],
        'invoice_returns' => ['daily_returns' => ['return_date']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
                }
            }
        }
    }
};
