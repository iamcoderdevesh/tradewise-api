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
        Schema::create('account_transactions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('trading_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $table->string('currency', 10);
            $table->decimal('delta', 28, 10);
            $table->enum('category', ['trade_settlement', 'fee', 'deposit', 'withdrawal', 'adjustment']);
            $table->decimal('balance_after', 28, 10);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('posting_key', 100);
            $table->string('description', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('account_transactions', function (Blueprint $table) {
            $table->unique(['trading_account_id', 'currency', 'posting_key'], 'account_transactions_posting_key_unique');
            $table->index(['trading_account_id', 'currency', 'created_at'], 'account_transactions_account_currency_created_idx');
            $table->index('category');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('account_transactions');
    }
};