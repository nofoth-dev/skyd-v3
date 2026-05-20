<?php

namespace App\Models;

use App\Services\FactorCalculator;
use App\Services\TaskScheduler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Project extends Model
{
    protected $fillable = [
        'client_id',
        'name',
        'description',
        'status',
        'sign_date',
        'start_date',
        'lod',
        'priority',
    ];

    protected $casts = [
        'sign_date' => 'date',
        'start_date' => 'date',
    ];

    protected $attributes = [
        'status' => 'in_progress',
        'lod' => '400',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(client::class);
    }

    public function workflow(): HasOne
    {
        return $this->hasOne(Workflow::class);
    }

    /**
     * Re-run the cost + schedule cascade after a factor (priority / lod / area)
     * has changed on the project or its client.
     *
     * Centralises what {@see \App\Http\Controllers\ProjectController::update}
     * used to inline, so the client controller can reuse it when a client
     * priority change cascades into every project under the client.
     *
     * @param array<string> $changedKeys  The fields just modified — controls
     *                                    whether expected_hours is recomputed
     *                                    (priority only) or just the chain.
     */
    public function recomputeAfterFactorChange(array $changedKeys): void
    {
        $clientHoursChanged   = (bool) array_intersect(['priority'], $changedKeys);
        $scheduleNeedsRebuild = (bool) array_intersect(['priority', 'lod', 'area'], $changedKeys);

        if (! $scheduleNeedsRebuild) {
            return;
        }

        $this->loadMissing('workflow.tasks.tsr', 'client');
        $factor    = app(FactorCalculator::class);
        $scheduler = TaskScheduler::fromConfig();

        $tasks = $this->workflow?->tasks ?? collect();

        // Subtasks are sliced from the parent's hours automatically — only
        // re-cost the top-level phases here.
        if ($clientHoursChanged) {
            foreach ($tasks->whereNull('parent_id') as $task) {
                $base = (float) (optional($task->tsr)->expect_hours ?? 0);
                if ($base > 0) {
                    $task->setRelation('workflow', $this->workflow);
                    $task->expected_hours = $factor->clientHours($base, $task);
                    $task->save();
                }
            }
        }

        foreach ($tasks->pluck('assigned_to')->filter()->unique() as $userId) {
            $scheduler->recomputeAssigneeQueue((int) $userId);
        }
    }
}
