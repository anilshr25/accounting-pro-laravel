<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salaries', function (Blueprint $table) {
            $table->string('payment_miti')->nullable()->after('payment_date');
        });

        Schema::table('salary_advances', function (Blueprint $table) {
            $table->string('advance_miti')->nullable()->after('advance_date');
        });
    }

    public function down(): void
    {
        Schema::table('salaries', function (Blueprint $table) {
            $table->dropColumn('payment_miti');
        });

        Schema::table('salary_advances', function (Blueprint $table) {
            $table->dropColumn('advance_miti');
        });
    }
};
