<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Task extends Model
{
    protected $fillable = [
        'completed_at',
        'name',
        'description',
        'importance',
        'one_time',
    ];

    /** @return BelongsToMany<Category, $this> */
    public function categories()
    {
        return $this->belongsToMany(Category::class)->withTimestamps();
    }
}
