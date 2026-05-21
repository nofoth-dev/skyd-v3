<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One-off task that isn't part of any project, workflow, or TSR. Carries
 * its own raw hours and KPI — no factor math, no scheduler chain. See
 * the migration for the rationale.
 */
class AdHocTask extends Model
{
    protected $fillable = [
        'assigned_to',
        'name',
        'description',
        'hours',
        'kpi_point',
        'assigned_date',
        'status',
        'employee_status',
        'opened_at',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'assigned_date' => 'date',
        'hours'         => 'decimal:2',
        'kpi_point'     => 'decimal:2',
        'opened_at'     => 'datetime',
        'started_at'    => 'datetime',
        'completed_at'  => 'datetime',
    ];

    /**
     * Mirror the DB defaults so the in-memory model matches what gets
     * persisted on INSERT. Eloquent doesn't auto-refresh DB-side defaults
     * after a write, so without these the `$task->status` property reads
     * null right after create() even though the row in DB is 'open'.
     */
    protected $attributes = [
        'status'          => 'open',
        'employee_status' => 'to_do',
        'hours'           => 0,
    ];

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
