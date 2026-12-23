<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deer_sighting_frames', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deer_sighting_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->timestampTz('observed_at', precision: 3);
            $table->float('deer_confidence');
            $table->json('guesses');
            $table->timestamps();
            $table->unique(['deer_sighting_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deer_sighting_frames');
    }
};
