<?php

namespace App\Models;

use Database\Factories\DeerCameraFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeerCamera extends Model
{
    /** @use HasFactory<DeerCameraFactory> */
    use HasFactory;

    protected $fillable = ['name', 'stream_key'];

    /** @return HasMany<DeerSighting, $this> */
    public function sightings(): HasMany
    {
        return $this->hasMany(DeerSighting::class);
    }
}
