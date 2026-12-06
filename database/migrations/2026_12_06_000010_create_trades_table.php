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
        Schema::create('trades', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('trading_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->enum('side', ['buy', 'sell']);
            $table->decimal('quantity', 28, 10);
            $table->decimal('price', 28, 10);
            $table->decimal('value', 28, 10);
            $table->decimal('fees', 28, 10)->default(0);
            $table->string('quote_source', 50);
            $table->timestamp('quote_timestamp');
            $table->timestamp('execution_timestamp')->useCurrent();
            $table->json('configuration_snapshot');
            $table->timestamps();
        });

        Schema::table('trades', function (Blueprint $table) {
            $table->unique('order_id', 'trades_order_id_unique');
            $table->index(['trading_account_id', 'created_at']);
            $table->index(['instrument_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trades');
    }
};