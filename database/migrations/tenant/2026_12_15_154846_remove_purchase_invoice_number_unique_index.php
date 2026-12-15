<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $indexes = DB::select("SHOW INDEX FROM purchase_orders");

        $exists = collect($indexes)->contains(
            fn ($index) => $index->Key_name ===
                'purchase_orders_purchase_invoice_number_unique'
        );

        if ($exists) {
            DB::statement(
                'ALTER TABLE purchase_orders DROP INDEX purchase_orders_purchase_invoice_number_unique'
            );
        }
    }

    public function down(): void
    {
        //
    }
};