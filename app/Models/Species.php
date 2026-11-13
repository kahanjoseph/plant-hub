<?php

namespace App\Models;

use Database\Factories\SpeciesFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Species extends Model
{
    /** @use HasFactory<SpeciesFactory> */
    use HasFactory;

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    public function plants(): HasMany
    {
        return $this->hasMany(Plant::class);
    }

    public function cultivars(): HasMany
    {
        return $this->hasMany(Cultivar::class);
    }
}
