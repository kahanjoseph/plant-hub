<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deer_training_frame_labels', function (Blueprint $table): void {
            $table->id();
            $table->string('file')->unique();
            $table->string('camera');
            $table->timestampTz('observed_at');
            $table->string('detector_kind');
            $table->string('label');
            $table->unsignedTinyInteger('deer_count')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->index(['camera', 'observed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deer_training_frame_labels');
    }
};
