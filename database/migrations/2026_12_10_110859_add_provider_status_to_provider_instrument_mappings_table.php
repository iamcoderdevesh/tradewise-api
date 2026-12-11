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
        Schema::table('provider_instrument_mappings', function (Blueprint $table) {
            $table->string('provider_status', 20)->nullable()->after('is_primary');
            $table->timestamp('last_synced_at')->nullable()->after('provider_status');
            $table->enum('sync_status', ['pending', 'synced', 'failed'])
                ->default('pending')
                ->after('last_synced_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('provider_instrument_mappings', function (Blueprint $table) {
            $table->dropColumn([
                'provider_status',
                'last_synced_at',
                'sync_status',
            ]);
        });
    }
};