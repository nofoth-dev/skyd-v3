<?php

namespace App\Models;

use App\Services\FactorCalculator;
use App\Services\TaskScheduler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
        'area',
        'priority',
    ];

    protected $casts = [
        'sign_date' => 'date',
        'start_date' => 'date',
        'area'       => 'integer',
        'lod'        => 'integer',
    ];

    protected $attributes = [
        'status'   => 'in_progress',
        'lod'      => '400',
        'priority' => 'standard',
    ];

    protected static function booted(): void
    {
        // State-machine guard: a project can't be in_progress / done / issues
        // until it actually has a workflow. Without this the CRM shows
        // ghost rows like "Acme Advisory Retainer: in_progress · + Create
        // workflow" — a status that promises work is happening while there
        // are no tasks to run. Snap unsupported transitions to `hold`
        // (the standby state) and let Workflow::saved promote it later.
        static::saving(function (Project $project) {
            // Early-exit if the status didn't just change. Save events fire
            // for every field, but the workflow-existence check only matters
            // when status transitioned into one of the workflow-requiring
            // states this turn. Saves the extra `Workflow::exists()` query
            // on every name/description/lod update.
            //
            // INSERTs always run the check: isDirty('status') returns false
            // when the incoming value matches the model's $attributes
            // default ('in_progress'), but a freshly-created project with no
            // workflow is exactly the state we need to snap down to 'hold'.
            $statusChanged = ! $project->exists || $project->isDirty('status');
            $needsWorkflow = in_array($project->status, ['in_progress', 'done', 'issues'], true);
            if (! $statusChanged || ! $needsWorkflow) {
                return;
            }
            // Workflow may not exist yet on INSERT, or may have just been
            // attached via applyToProject. Re-query rather than trust the
            // cached relation.
            $hasWorkflow = $project->exists
                ? Workflow::where('project_id', $project->id)->exists()
                : false;
            if (! $hasWorkflow) {
                $project->status = 'hold';
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(client::class);
    }

    public function workflow(): HasOne
    {
        return $this->hasOne(Workflow::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Aggregated financial state — kept derived so we never have to sync a
     * column. Returns 'paid' once every payment row has a received_at, 'pending'
     * otherwise. 'none' when the ledger is empty so the UI can distinguish
     * "no instalments set up yet" from "instalments exist but unpaid".
     */
    public function financialStatus(): string
    {
        $payments = $this->relationLoaded('payments') ? $this->payments : $this->payments()->get();

        if ($payments->isEmpty()) {
            return 'none';
        }

        return $payments->every(fn (Payment $p) => $p->received_at !== null) ? 'paid' : 'pending';
    }

    /**
     * Total billed (sum of every payment row's amount) and total received so
     * far. Single helper so the index page and project detail don't drift.
     */
    public function paymentTotals(): array
    {
        $payments = $this->relationLoaded('payments') ? $this->payments : $this->payments()->get();

        return [
            'billed'    => (float) $payments->sum('amount'),
            'received'  => (float) $payments->where('received_at', '!=', null)->sum('amount'),
            'count'     => $payments->count(),
            'received_count' => $payments->whereNotNull('received_at')->count(),
        ];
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

        // Subtasks live in the subtasks table now (workflow_tasks.parent_id
        // was dropped); slicing happens automatically via Subtask::rebalanceFor
        // when the parent's expected_hours changes here.
        if ($clientHoursChanged) {
            foreach ($tasks as $task) {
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
