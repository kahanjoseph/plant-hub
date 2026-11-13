<?php

namespace App\Models;

use Database\Factories\CultivarFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Cultivar extends Model
{
    /** @use HasFactory<CultivarFactory> */
    use HasFactory;

    public function plants(): BelongsToMany
    {
        return $this->belongsToMany(Plant::class)->withTimestamps();
    }

    public function plantCultivars(): HasMany
    {
        return $this->hasMany(PlantCultivar::class);
    }

    public function species(): BelongsTo
    {
        return $this->belongsTo(Species::class);
    }
}
