<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salaries', function (Blueprint $table) {
            $table->decimal('bonus_amount', 15, 2)->default(0)->after('amount');
            $table->decimal('deduction_amount', 15, 2)->default(0)->after('bonus_amount');

            $table->enum('status', [
                'pending',
                'partial',
                'paid'
            ])->default('pending')->change();
        });
    }

    public function down(): void
    {
        Schema::table('salaries', function (Blueprint $table) {
            $table->dropColumn([
                'bonus_amount',
                'deduction_amount',
            ]);

            $table->enum('status', ['pending', 'paid'])
                ->default('pending')->change();
        });
    }
};
