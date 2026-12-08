<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Spend ledger for the Fire API: one row per chat call, written BEFORE the call
        // (status 'pending', reserved_usd = worst-case cost) so the monthly cap holds
        // even while a call is in flight.
        Schema::create('fire_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->nullable()->index();
            $table->string('model', 80);
            // pending -> done | failed (no charge) | unknown (outcome unclear: counted at reserved_usd)
            $table->string('status', 10)->default('pending');
            $table->decimal('reserved_usd', 10, 6);
            $table->decimal('price_usd', 10, 6)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->string('call_id', 64)->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fire_calls');
    }
};
