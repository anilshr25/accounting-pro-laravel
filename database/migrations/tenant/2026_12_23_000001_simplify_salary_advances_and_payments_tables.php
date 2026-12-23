<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_advances', function (Blueprint $table) {
            $table->string('month')->nullable()->after('employee_id');
        });

        Schema::table('salary_payments', function (Blueprint $table) {
            $table->string('payment_miti')->nullable()->after('payment_date');
            $table->dropColumn(['payment_type', 'payment_method', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::table('salary_payments', function (Blueprint $table) {
            $table->string('payment_type')->default('regular')->after('amount');
            $table->string('payment_method')->nullable()->after('payment_date');
            $table->string('reference')->nullable()->after('payment_method');
            $table->dropColumn('payment_miti');
        });

        Schema::table('salary_advances', function (Blueprint $table) {
            $table->dropColumn('month');
        });
    }
};
