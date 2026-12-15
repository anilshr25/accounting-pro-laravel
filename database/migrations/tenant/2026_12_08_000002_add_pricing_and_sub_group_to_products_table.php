<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('sub_group_id')->nullable()->after('category')
                ->constrained('sub_groups')->cascadeOnUpdate()->nullOnDelete();
            $table->decimal('sell_price', 15, 3)->nullable()->after('rate');
            $table->decimal('cost_price', 15, 3)->default(0)->after('sell_price');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['sub_group_id']);
            $table->dropColumn(['sub_group_id', 'sell_price', 'cost_price']);
        });
    }
};
