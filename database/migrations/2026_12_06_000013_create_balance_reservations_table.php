<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('balance_reservations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('trading_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $table->string('currency', 10);
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->decimal('reserved_amount', 28, 10);
            $table->enum('status', ['active', 'released', 'settled'])->default('active');
            $table->timestamps();
        });

        Schema::table('balance_reservations', function (Blueprint $table) {
            $table->unique('order_id', 'balance_reservations_order_id_unique');
            $table->index(['trading_account_id', 'status']);
            $table->index(['trading_account_id', 'currency']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('balance_reservations');
    }
};