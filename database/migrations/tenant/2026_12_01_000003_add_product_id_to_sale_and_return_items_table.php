<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected array $itemTables = [
        'invoice_items' => 'invoices',
        'purchase_return_items' => 'purchase_returns',
        'invoice_return_items' => 'invoice_returns',
    ];

    public function up(): void
    {
        foreach (array_keys($this->itemTables) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('product_id')->nullable()->after('description')
                    ->constrained()->nullOnDelete();
            });
        }

        Schema::dropIfExists('stocks');
    }

    public function down(): void
    {
        foreach (array_keys($this->itemTables) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['product_id']);
                $table->dropColumn('product_id');
            });
        }

        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 15, 3)->default(0);
            $table->timestamps();
        });
    }
};
