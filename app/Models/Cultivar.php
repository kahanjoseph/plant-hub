<?php

namespace App\Models;

use Database\Factories\CultivarFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cultivar extends Model
{
    /** @use HasFactory<CultivarFactory> */
    use HasFactory;

    /** @return BelongsToMany<Plant, $this> */
    public function plants(): BelongsToMany
    {
        return $this->belongsToMany(Plant::class)->withTimestamps();
    }

    /** @return HasMany<PlantCultivar, $this> */
    public function plantCultivars(): HasMany
    {
        return $this->hasMany(PlantCultivar::class);
    }

    /** @return BelongsTo<Species, $this> */
    public function species(): BelongsTo
    {
        return $this->belongsTo(Species::class);
    }
}
