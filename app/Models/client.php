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
        'status',
    ];

    protected $attributes = [
        'status' => 'client',
    ];

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * Extra (ad-hoc) tasks logged against this client/prospect before — or
     * instead of — a real project exists.
     */
    public function adHocTasks(): HasMany
    {
        return $this->hasMany(AdHocTask::class, 'client_id');
    }

    /** A potential client we may convert into a real one later. */
    public function isProspect(): bool
    {
        return $this->status === 'prospect';
    }

    public function scopeProspects($query)
    {
        return $query->where('status', 'prospect');
    }

    public function scopeRealClients($query)
    {
        return $query->where('status', 'client');
    }
}
