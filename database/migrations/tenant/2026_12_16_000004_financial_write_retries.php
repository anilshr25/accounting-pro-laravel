<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DOCUMENTS = ['invoices', 'cheques', 'payments'];

    public function up(): void
    {
        if (! Schema::hasTable('financial_requests')) {
            Schema::create('financial_requests', function (Blueprint $table) {
                $table->char('request_key', 64)->primary();
                $table->char('fingerprint', 64);
                $table->text('response')->nullable();
                $table->timestamp('created_at')->index();
            });
        }
        foreach (self::DOCUMENTS as $table) {
            if (! Schema::hasColumn($table, 'revision')) {
                Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('revision')->default(1));
            }
        }
    }

    public function down(): void
    {
        foreach (self::DOCUMENTS as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('revision'));
        }
        Schema::dropIfExists('financial_requests');
    }
};
