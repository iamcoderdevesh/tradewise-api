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
        Schema::create('positions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('trading_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->decimal('net_quantity', 28, 10)->default(0);
            $table->decimal('average_entry_price', 28, 10)->nullable();
            $table->decimal('realized_pnl', 28, 10)->default(0);
            $table->decimal('unrealized_pnl', 28, 10)->default(0);
            $table->decimal('last_price', 28, 10)->nullable();
            $table->timestamp('last_price_at')->nullable();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
        });

        Schema::table('positions', function (Blueprint $table) {
            $table->unique(['trading_account_id', 'instrument_id'], 'positions_account_instrument_unique');
            $table->index('trading_account_id');
            $table->index('instrument_id');
            $table->index('net_quantity');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('positions');
    }
};