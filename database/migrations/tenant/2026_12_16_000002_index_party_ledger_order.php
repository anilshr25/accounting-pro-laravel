<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('ledgers', 'ledger_party_order')) {
            Schema::table('ledgers', fn (Blueprint $table) => $table->index(['party_type', 'party_id', 'deleted_at', 'date', 'id'], 'ledger_party_order'));
        }
    }

    public function down(): void
    {
        Schema::table('ledgers', fn (Blueprint $table) => $table->dropIndex('ledger_party_order'));
    }
};
