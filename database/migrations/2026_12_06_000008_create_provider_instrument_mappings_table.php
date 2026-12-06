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
        Schema::create('provider_instrument_mappings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('instrument_id')->constrained('instruments')->restrictOnDelete();
            $table->foreignId('market_data_provider_id')->constrained('market_data_providers')->restrictOnDelete();
            $table->string('provider_symbol', 100);
            $table->string('provider_exchange', 50)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::table('provider_instrument_mappings', function (Blueprint $table) {
            $table->unique(['instrument_id', 'market_data_provider_id'], 'provider_mappings_instrument_provider_unique');
            $table->unique(['market_data_provider_id', 'provider_symbol'], 'provider_mappings_provider_symbol_unique');
            $table->index('instrument_id');
            $table->index('market_data_provider_id');
            $table->index('provider_symbol');
            $table->index('is_primary');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('provider_instrument_mappings');
    }
};