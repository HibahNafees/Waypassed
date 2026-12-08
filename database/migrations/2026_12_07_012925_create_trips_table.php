<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->text('request');
            $table->date('start_date')->nullable();
            $table->unsignedTinyInteger('travelers')->default(1);
            // queued -> building -> checking -> (fixing -> checking) -> done | failed
            $table->string('status', 20)->default('queued');
            $table->string('progress')->nullable();
            $table->json('plan')->nullable();      // what the model submitted (last version)
            $table->json('evidence')->nullable();  // every tool result the plan may cite, by source id
            $table->json('checks')->nullable();    // fact-check report, per item
            $table->json('routes')->nullable();    // per-day route geometry for the map and downloads
            $table->json('usage')->nullable();     // token totals, for cost tracking
            $table->text('error')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trips');
    }
};
