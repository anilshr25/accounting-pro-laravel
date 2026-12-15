<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_advances', function (Blueprint $table) {
            $table->id();

            $table->foreignId('employee_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->decimal('amount', 15, 2);
            $table->decimal('adjusted_amount', 15, 2)->default(0);

            $table->date('advance_date');

            $table->string('payment_method')->nullable();
            $table->string('reference')->nullable();

            $table->enum('status', [
                'pending',
                'partial',
                'adjusted'
            ])->default('pending');

            $table->text('remarks')->nullable();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_advances');
    }
};

