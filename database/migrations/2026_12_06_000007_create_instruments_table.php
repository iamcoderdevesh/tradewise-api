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
        Schema::create('instruments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('market_id')->constrained('markets')->restrictOnDelete();
            $table->string('symbol', 50);
            $table->string('display_name', 150);
            $table->string('base_currency', 10)->nullable();
            $table->string('quote_currency', 10);
            $table->unsignedTinyInteger('price_precision')->default(2);
            $table->unsignedTinyInteger('quantity_precision')->default(0);
            $table->decimal('tick_size', 28, 10)->default('0.01');
            $table->decimal('quantity_step', 28, 10)->default(1);
            $table->decimal('min_order_quantity', 28, 10)->default(1);
            $table->decimal('min_order_notional', 28, 10)->nullable();
            $table->decimal('lot_size', 28, 10)->default(1);
            $table->enum('status', ['active', 'suspended', 'delisted'])->default('active');
            $table->timestamps();
        });

        Schema::table('instruments', function (Blueprint $table) {
            $table->unique(['market_id', 'symbol'], 'instruments_market_symbol_unique');
            $table->index('market_id');
            $table->index('status');
            $table->index('quote_currency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('instruments');
    }
};