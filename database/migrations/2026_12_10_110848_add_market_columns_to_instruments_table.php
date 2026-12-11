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
        Schema::table('instruments', function (Blueprint $table) {
            $table->boolean('is_tradable')->default(false)->after('status');
            $table->decimal('market_min_qty', 28, 10)->nullable()->after('is_tradable');
            $table->decimal('market_max_qty', 28, 10)->nullable()->after('market_min_qty');
            $table->decimal('market_step_size', 28, 10)->nullable()->after('market_max_qty');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('instruments', function (Blueprint $table) {
            $table->dropColumn([
                'is_tradable',
                'market_min_qty',
                'market_max_qty',
                'market_step_size',
            ]);
        });
    }
};