<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deer_sightings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('deer_camera_id')->constrained()->restrictOnDelete();
            $table->uuid('event_id')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->float('confidence')->nullable();
            $table->string('review_status');
            $table->string('alert_status');
            $table->string('clip_status');
            $table->unsignedBigInteger('clip_bytes')->nullable();
            $table->timestamps();
            $table->unique(['deer_camera_id', 'event_id']);
            $table->index(['deer_camera_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deer_sightings');
    }
};
