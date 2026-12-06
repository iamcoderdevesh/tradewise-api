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
        Schema::create('account_balances', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('trading_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $table->string('currency', 10);
            $table->decimal('available_balance', 28, 10)->default(0);
            $table->decimal('reserved_balance', 28, 10)->default(0);
            $table->timestamps();
        });

        Schema::table('account_balances', function (Blueprint $table) {
            $table->unique(['trading_account_id', 'currency'], 'account_balances_account_currency_unique');
            $table->index('trading_account_id');
            $table->index('currency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('account_balances');
    }
};