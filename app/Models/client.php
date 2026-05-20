<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class client extends Model
{
    protected $fillable = [
        'name',
        'email',
        'phone',
        'address',
        'priority',
    ];

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }
}
