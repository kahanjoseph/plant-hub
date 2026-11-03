<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlantCultivar extends Model
{
    /** @use HasFactory<\Database\Factories\PlantCultivarFactory> */
    use HasFactory;

    protected $table = 'cultivars';
}
