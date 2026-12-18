<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('stock_movements', 'stock_quantity_by_direction')) {
            Schema::table('stock_movements', fn (Blueprint $table) => $table->index(['product_id', 'direction', 'product_type_id', 'quantity'], 'stock_quantity_by_direction'));
        }
    }

    public function down(): void
    {
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropIndex('stock_quantity_by_direction'));
    }
};
