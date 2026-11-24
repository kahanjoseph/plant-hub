<?php

namespace App\Models;

use Database\Factories\FamilyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Family extends Model
{
    /** @use HasFactory<FamilyFactory> */
    use HasFactory;

    /** @return HasMany<Species, $this> */
    public function species(): HasMany
    {
        return $this->hasMany(Species::class);
    }

    /** @return HasManyThrough<Plant, Species, $this> */
    public function plants(): HasManyThrough
    {
        return $this->hasManyThrough(Plant::class, Species::class);
    }
}
