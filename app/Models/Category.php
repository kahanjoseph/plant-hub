<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Category extends Model
{
    /** @return BelongsToMany<Task, $this> */
    public function tasks()
    {
        return $this->belongsToMany(Task::class)->withTimestamps();
    }
}
