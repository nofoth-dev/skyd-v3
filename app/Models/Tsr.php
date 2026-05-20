<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tsr extends Model
{
    protected $fillable = [
        'name',
        'description',
        'method',
        'kind',
        'parent_tsr_id',
        'expect_hours',
        'actual_hours',
        'factor',
        'est_hours',
        'KPI',
        'case',
    ];

    public function workflows(): HasMany
    {
        return $this->hasMany(Workflow::class);
    }

    /**
     * The main TSR this subtask TSR sits under. Null for main-kind TSRs.
     */
    public function parentTsr(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_tsr_id');
    }

    /**
     * Subtask TSRs registered under this main TSR.
     */
    public function subtaskTsrs(): HasMany
    {
        return $this->hasMany(self::class, 'parent_tsr_id')->where('kind', 'subtask');
    }

    /**
     * Engineers qualified to perform this TSR task type.
     * Empty list = open to anyone (no restriction).
     */
    public function eligibleUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tsr_user', 'tsr_id', 'user_id')->withTimestamps();
    }
}
