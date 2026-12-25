<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deer_model_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deer_sighting_id')->constrained()->cascadeOnDelete();
            $table->string('model');
            $table->string('status');
            $table->float('fps')->nullable();
            $table->timestampTz('first_deer_at', precision: 3)->nullable();
            $table->float('deer_confidence')->nullable();
            $table->timestampTz('first_person_at', precision: 3)->nullable();
            $table->float('person_confidence')->nullable();
            $table->timestamps();
            $table->unique(['deer_sighting_id', 'model']);
        });

        Schema::table('deer_sightings', function (Blueprint $table): void {
            $table->timestampTz('clip_started_at', precision: 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deer_sightings', function (Blueprint $table): void {
            $table->dropColumn('clip_started_at');
        });
        Schema::dropIfExists('deer_model_runs');
    }
};
