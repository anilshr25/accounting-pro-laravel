<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('product_type_id')->nullable()->after('type')->constrained('product_types')->nullOnDelete();
            $table->foreignId('product_unit_id')->nullable()->after('unit')->constrained('product_units')->nullOnDelete();
            $table->foreignId('product_category_id')->nullable()->after('category')->constrained('product_categories')->nullOnDelete();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('product_type_id')->nullable()->after('product_id')->constrained('product_types')->nullOnDelete();
            $table->index(['product_id', 'product_type_id']);
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['product_id', 'product_type_id']);
            $table->dropConstrainedForeignId('product_type_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_category_id');
            $table->dropConstrainedForeignId('product_unit_id');
            $table->dropConstrainedForeignId('product_type_id');
        });
    }
};
