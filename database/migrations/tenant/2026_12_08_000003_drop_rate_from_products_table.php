<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'rate')) {
            return;
        }

        DB::table('products')
            ->whereNull('sell_price')
            ->update(['sell_price' => DB::raw('rate')]);

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('rate');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'rate')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('rate', 15, 3)->nullable()->after('unit');
        });

        DB::table('products')->update(['rate' => DB::raw('sell_price')]);
    }
};
