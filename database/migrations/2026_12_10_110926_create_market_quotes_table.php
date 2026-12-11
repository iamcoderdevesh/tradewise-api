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
        Schema::create('market_quotes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('instrument_id')
                ->constrained('instruments')
                ->restrictOnDelete();
            $table->string('provider_code', 50)
                ->default('binance');
            $table->decimal('bid_price', 28, 10)->nullable();
            $table->decimal('bid_quantity', 28, 10)->nullable();
            $table->decimal('ask_price', 28, 10)->nullable();
            $table->decimal('ask_quantity', 28, 10)->nullable();
            $table->unsignedBigInteger('bid_ask_update_id')->nullable();
            $table->unsignedBigInteger('bid_ask_receive_time')->nullable();
            $table->string('bid_ask_source', 30)->nullable();
            $table->decimal('last_price', 28, 10)->nullable();
            $table->decimal('last_quantity', 28, 10)->nullable();
            $table->unsignedBigInteger('last_event_time')->nullable();
            $table->unsignedBigInteger('last_trade_time')->nullable();
            $table->unsignedBigInteger('last_trade_id')->nullable();
            $table->unsignedBigInteger('last_receive_time')->nullable();
            $table->string('last_source', 30)->nullable();
            $table->timestamps();
        });

        Schema::table('market_quotes', function (Blueprint $table) {
            $table->unique(['instrument_id', 'provider_code'], 'market_quotes_instrument_provider_unique');
            $table->index('bid_ask_receive_time', 'market_quotes_bid_ask_receive_time_index');
            $table->index('last_receive_time', 'market_quotes_last_receive_time_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('market_quotes');
    }
};