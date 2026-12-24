<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deer_sightings', function (Blueprint $table): void {
            $table->string('kind')->default('deer');
        });
    }

    public function down(): void
    {
        Schema::table('deer_sightings', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
