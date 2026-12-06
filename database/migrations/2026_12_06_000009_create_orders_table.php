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
        Schema::create('orders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('trading_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->enum('side', ['buy', 'sell']);
            $table->enum('order_type', ['MARKET'])->default('MARKET');
            $table->decimal('quantity', 28, 10);
            $table->decimal('filled_quantity', 28, 10)->default(0);
            $table->decimal('remaining_quantity', 28, 10)->default(0);
            $table->decimal('average_price', 28, 10)->nullable();
            $table->enum('status', ['pending', 'filled', 'cancelled', 'rejected'])->default('pending');
            $table->string('rejection_reason', 255)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->string('request_payload_hash', 64)->nullable();
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unique(['trading_account_id', 'idempotency_key'], 'orders_account_idempotency_unique');
            $table->index(['trading_account_id', 'status']);
            $table->index(['instrument_id', 'status']);
            $table->index('idempotency_key');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};