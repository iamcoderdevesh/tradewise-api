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
        Schema::create('markets', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('exchange_id')->constrained('exchanges')->restrictOnDelete();
            $table->foreignId('asset_class_id')->constrained('asset_classes')->restrictOnDelete();
            $table->string('code', 50);
            $table->string('name', 100);
            $table->unsignedSmallInteger('quote_freshness_threshold_seconds')->default(5);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('markets', function (Blueprint $table) {
            $table->unique(['exchange_id', 'asset_class_id', 'code'], 'markets_exchange_asset_class_code_unique');
            $table->index('is_active');
            $table->index('exchange_id');
            $table->index('asset_class_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('markets');
    }
};