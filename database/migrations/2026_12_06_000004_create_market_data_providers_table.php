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
        Schema::create('market_data_providers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('code', 50)->unique('market_data_providers_code_unique');
            $table->string('name', 100);
            $table->string('base_url', 255)->nullable();
            $table->json('supported_asset_classes')->nullable();
            $table->json('config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('market_data_providers', function (Blueprint $table) {
            $table->index('is_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('market_data_providers');
    }
};