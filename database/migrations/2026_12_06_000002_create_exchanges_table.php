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
        Schema::create('exchanges', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('code', 50)->unique('exchanges_code_unique');
            $table->string('name', 100);
            $table->char('country', 2)->nullable();
            $table->string('timezone', 50);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('exchanges', function (Blueprint $table) {
            $table->index('is_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchanges');
    }
};