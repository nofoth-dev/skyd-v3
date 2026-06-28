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
        'address',
        'priority',
        'contract_value',   // accounting Phase 1
        'currency',         // accounting Phase 1 (defaults OMR)
        'hold_reason',      // why the project is paused (set when status=hold)
        'hold_until',       // when the pause is meant to end
        'hold_notified_at', // set once admin/PM were pinged the hold expired
    ];

    protected $casts = [
        'sign_date'        => 'date',
        'start_date'       => 'date',
        'area'             => 'integer',
        'lod'              => 'integer',
        'contract_value'   => 'decimal:2',
        'hold_until'       => 'date',
        'hold_notified_at' => 'datetime',
    ];

    protected $attributes = [
        'status'   => 'in_progress',
        'lod'      => '400',
        'priority' => 'standard',
    ];

    protected static function booted(): void
    {
        // State-machine guard: a project can't be in_progress / waiting / done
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
            $needsWorkflow = in_array($project->status, ['in_progress', 'waiting', 'done'], true);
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

        // Starting trigger: a project "starts" the moment it gets a start_date.
        // There is no manual Start button — setting start_date kicks the pending
        // workflow into in_progress, which opens + auto-starts the first task
        // (and the cascade flows from there as each task is approved).
        static::updated(function (Project $project) {
            if (! $project->wasChanged('start_date') || ! $project->start_date) {
                return;
            }
            // A held project is frozen — picking a start_date must NOT auto-start
            // its workflow. Workflow::start() doesn't itself check the hold, and
            // its in_progress flip would trip Workflow::saved into promoting the
            // held project back to in_progress (silently lifting a genuine hold
            // and auto-starting tasks). Resume the project first; the workflow
            // is still pending, so it starts the moment hold is lifted via the
            // normal resume path's no-op-safe re-evaluation.
            if ($project->status === 'hold') {
                return;
            }
            // Fresh query rather than $project->workflow: applyToProject checks
            // ->workflow (caching a null relation) BEFORE creating the workflow,
            // so the cached relation would be a stale null here.
            $workflow = $project->workflow()->where('status', 'pending')->first();
            // Only start a workflow that actually has tasks — Workflow::start()
            // throws DomainException on an empty one, which would otherwise
            // bubble up as a 500 on an unrelated project update.
            if ($workflow && $workflow->tasks()->exists()) {
                $workflow->start();
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(client::class);
    }

    /**
     * True once a held project has reached (or passed) its `hold_until` date.
     * Used by the daily `holds:notify-expired` command to decide who to ping.
     * `hold_until` is a date cast, so "expired" means today is on or after it.
     */
    public function holdExpired(): bool
    {
        return $this->status === 'hold'
            && $this->hold_until !== null
            && $this->hold_until->startOfDay()->lte(now()->startOfDay());
    }

    public function workflow(): HasOne
    {
        return $this->hasOne(Workflow::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('sort_order')->orderBy('id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class)->orderByDesc('paid_at')->orderByDesc('id');
    }

    /**
     * Total spent on this project. MVP — single number, no breakdown by
     * category. Subtract from received in the project detail to surface a
     * very rough net profit. Currency stays OMR firm-wide so a plain sum
     * is meaningful.
     */
    public function expenseTotal(): float
    {
        $rows = $this->relationLoaded('expenses') ? $this->expenses : $this->expenses()->get();
        return round((float) $rows->sum('amount'), 2);
    }

    /**
     * Aggregated financial state — kept derived so we never have to sync a
     * column. With Phase 1 (received_amount, partial payments) + Phase 4
     * (adjustments), the rule is:
     *
     *   none    : ledger is empty
     *   partial : at least one received row, but received < billed
     *   paid    : received ≥ billed (after adjustments)
     *   pending : has rows but nothing received
     *
     * Net adjustments (discounts + write-offs) reduce billed; refunds
     * reduce received — see PaymentAdjustment for the sign rules.
     */
    public function financialStatus(): string
    {
        $totals = $this->paymentTotals();
        if ($totals['count'] === 0) {
            return 'none';
        }
        // 'paid' = nothing left owed. Normally received ≥ billed (billed > 0),
        // but discounts / write-offs can net billed down to 0 (or below) after
        // money was collected — that's fully settled too, not a perpetual
        // 'partial'. outstanding = round(billed − received).
        if ($totals['outstanding'] <= 0 && ($totals['received'] > 0 || $totals['billed'] > 0)) {
            return 'paid';
        }
        if ($totals['received'] > 0) {
            return 'partial';
        }
        return 'pending';
    }

    /**
     * Billed / received / outstanding totals folded with adjustments.
     * Billed = Σ payment.amount − Σ (discount + write_off)
     * Received = Σ effective_received_amount − Σ refunds
     *
     * Single helper so /payments-page and project detail don't drift.
     */
    public function paymentTotals(): array
    {
        $payments = $this->relationLoaded('payments')
            ? $this->payments
            : $this->payments()->with('adjustments')->get();

        $billed   = 0.0;
        $received = 0.0;
        $receivedCount = 0;

        foreach ($payments as $p) {
            $billed   += (float) $p->amount;
            $received += $p->effectiveReceivedAmount();
            if ($p->received_at !== null) $receivedCount++;

            // Fold each row's adjustments into the right total.
            $adjs = $p->relationLoaded('adjustments') ? $p->adjustments : $p->adjustments()->get();
            foreach ($adjs as $a) {
                $billed   += $a->signedBilledDelta();
                $received += $a->signedReceivedDelta();
            }
        }

        return [
            'billed'         => round($billed, 2),
            'received'       => round($received, 2),
            'outstanding'    => round($billed - $received, 2),
            'count'          => $payments->count(),
            'received_count' => $receivedCount,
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
                // Don't rewrite billed K on settled tasks — already invoiced.
                if (in_array($task->status, ['done', 'skipped'], true)) {
                    continue;
                }
                $base = (float) (optional($task->tsr)->expect_hours ?? 0);
                if ($base > 0) {
                    $task->setRelation('workflow', $this->workflow);
                    $task->expected_hours = $factor->clientHours($base, $task);
                    // saveQuietly + explicit rebalance: the non-quiet save would
                    // re-fire the saved-hook chain rebuild (double work with the
                    // assignee loop below). The `updated` hook normally calls
                    // Subtask::rebalanceFor on an expected_hours change, so do it
                    // ourselves here to keep slices in sync.
                    $task->saveQuietly();
                    if ($task->subtasks()->exists()) {
                        \App\Models\Subtask::rebalanceFor($task->id);
                    }
                }
            }
        }

        // Re-chain every engineer with work on this project. A phase that owns
        // subtasks is an unassigned container (assigned_to = NULL); the real
        // assignment lives on the Subtask rows, so union both sets — otherwise
        // engineers who only own subtasks keep stale P/Q/S after a factor change.
        $subAssignees = \App\Models\Subtask::whereIn('task_id', $tasks->pluck('id'))
            ->whereNotNull('assigned_to')
            ->pluck('assigned_to');

        foreach ($tasks->pluck('assigned_to')->concat($subAssignees)->filter()->unique() as $userId) {
            $scheduler->recomputeAssigneeQueue((int) $userId);
        }
    }
}
