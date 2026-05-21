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

    protected static function booted(): void
    {
        // Auto-timestamp lifecycle transitions. Ad-hoc tasks have no
        // separate scheduler / no R-column override — when the assignee
        // marks themselves done, that IS the completion event, so stamp
        // completed_at automatically (the equivalent of the workflow
        // task's R / manual_override_finish). Similarly, the first time
        // an engineer flips to in_progress, capture started_at.
        static::saving(function (AdHocTask $task) {
            $origEmp    = $task->getOriginal('employee_status');
            $origStatus = $task->getOriginal('status');

            // Transition: → done (via either employee_status or status).
            $becameDone = ($task->isDirty('employee_status') && $task->employee_status === 'done' && $origEmp !== 'done')
                       || ($task->isDirty('status') && $task->status === 'done' && $origStatus !== 'done');
            if ($becameDone) {
                if (! $task->started_at) {
                    $task->started_at = now();
                }
                if (! $task->completed_at) {
                    $task->completed_at = now();
                }
                // Mirror engineer-mark-done into the lifecycle status so
                // the row reads "done" everywhere consistently, not just
                // in the Employee column.
                if ($task->employee_status === 'done' && $task->status !== 'done' && $task->status !== 'cancelled') {
                    $task->status = 'done';
                }
            }

            // Transition: → in_progress (first start).
            $becameInProgress = ($task->isDirty('employee_status') && $task->employee_status === 'in_progress' && $origEmp !== 'in_progress')
                             || ($task->isDirty('status') && $task->status === 'in_progress' && $origStatus !== 'in_progress');
            if ($becameInProgress && ! $task->started_at) {
                $task->started_at = now();
            }

            // Transition: away from done (admin un-completes a row).
            // Clear completed_at so the timestamp doesn't lie about a
            // finish that's been reversed.
            $unCompleted = ($task->isDirty('employee_status') && $task->employee_status !== 'done' && $origEmp === 'done')
                        || ($task->isDirty('status') && $task->status !== 'done' && $origStatus === 'done');
            if ($unCompleted) {
                $task->completed_at = null;
            }
        });
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
