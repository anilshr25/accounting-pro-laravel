<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected array $oldColumns = [
        'item_group_id',
        'item_category_id',
        'item_sub_category_id',
        'item_type_id',
        'stock_unit_id',
    ];

    public function up(): void
    {
        foreach ($this->oldColumns as $column) {
            if (! Schema::hasColumn('products', $column)) {
                continue;
            }

            Schema::table('products', function (Blueprint $table) use ($column) {
                if (Schema::hasIndex('products', "products_{$column}_foreign")) {
                    $table->dropForeign([$column]);
                }
                $table->dropColumn($column);
            });
        }

        Schema::table('products', function (Blueprint $table) {
            $table->string('unit')->nullable()->change();
            $table->string('category')->nullable()->change();
            $table->string('type')->nullable()->after('category');
            $table->decimal('quantity', 15, 3)->default(0)->after('rate');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['quantity', 'type']);
        });
    }
};
