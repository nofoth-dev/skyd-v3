<?php

namespace App\Models;

use App\Notifications\PaymentTaskOpenedNotification;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\TaskOpenedNotification;
use App\Notifications\TaskReadyToCloseNotification;
use App\Services\FactorCalculator;
use App\Services\TaskScheduler;
use Illuminate\Support\Facades\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * The "root" task of a workflow. Carries case / method / factor / hours.
 * Subtasks live in their own table — see {@see Subtask} — and are reached
 * via the subtasks() relation. Workflow tasks have no concept of nesting
 * themselves anymore.
 */
class WorkflowTask extends Model
{
    protected $fillable = [
        'workflow_id',
        'reworked_from_id',
        'name',
        'description',
        'position',
        'order',
        'status',
        'status_before_hold',
        'employee_status',
        'assigned_to',
        'tsr_id',
        'case',
        'assigned_date',
        'queue_order',
        'expected_hours',
        'employee_hours_factor',
        'client_expected_finish',
        'actual_expected_finish',
        'manual_override_finish',
        'delay_working_days',
        'opened_at',
        'started_at',
        'completed_at',
        // Coordination feature — manual "data sent to client/third party" flag
        // and the recurring-reminder guard. Deliberately NOT in $scheduleFields
        // below, so toggling them never triggers a P/Q/S recompute.
        'coordination_sent',
        'coordination_notified_at',
        // When the engineer marked their part done — the reminder cycle anchor.
        'employee_done_at',
    ];

    protected $casts = [
        'assigned_date'          => 'date',
        'expected_hours'         => 'decimal:2',
        'employee_hours_factor'  => 'decimal:3',
        'client_expected_finish' => 'datetime',
        'actual_expected_finish' => 'datetime',
        'manual_override_finish' => 'datetime',
        'opened_at'              => 'datetime',
        'started_at'             => 'datetime',
        'completed_at'           => 'datetime',
        'coordination_sent'      => 'boolean',
        'coordination_notified_at' => 'datetime',
        'employee_done_at'       => 'datetime',
    ];

    /**
     * Lifecycle hook map — keep this in mind before adding new ones.
     *
     * On INSERT (in execution order):
     *   1. creating  : derive expected_hours from TSR baseline × case × priority
     *   2. created   : materialise subtasks from the TSR catalog
     *                  + openIfReady() if workflow is already past 'pending'
     *   3. saved     : notify newly-assigned engineer (TaskAssignedNotification)
     *                  + recompute scheduling (P/Q/S) + recompute assignee queue
     *
     * On UPDATE (in execution order):
     *   1. updating  : recompute expected_hours if case or tsr_id changed
     *                  (and user didn't manually override)
     *   2. updated   : if expected_hours just changed, rebalance subtask slices
     *   3. saved     : notify newly-assigned engineer (if assigned_to flipped),
     *                  notify if task is open + assignee changed
     *                  + recompute scheduling for this task
     *                  + recompute BOTH old and new assignee queues (Wave 1.2)
     *
     * Why this ordering matters:
     *   - The scheduler in `saved` reads expected_hours that `updating` set,
     *     and writes back via saveQuietly so it doesn't loop back to `saved`.
     *   - Subtask rebalancing reads the parent's new expected_hours, which
     *     means `updated` has to come before any subtask save fires its
     *     own re-rebalance.
     *   - `created`'s openIfReady() can prematurely open a task before its
     *     DAG edges exist — Workflow::syncFromTemplate compensates by
     *     re-locking + re-evaluating after wiring prereqs.
     */
    protected static function booted(): void
    {
        // Picking an assignee auto-stamps the assigned date (J) when none is set
        // yet — the date is what column P needs, so it shouldn't be a separate
        // manual step. Fires before creating/updating so the value is persisted
        // in the same save and the scheduler picks it up.
        static::saving(function (WorkflowTask $task) {
            if ($task->assigned_to !== null && $task->assigned_date === null) {
                $task->assigned_date = now()->toDateString();
            }

            // Stamp the moment the engineer marks their part done — the
            // coordination reminder cycle counts from here (not from open time).
            // Keep the first stamp across later saves; clear it if the task is
            // reopened to a non-done employee status.
            if ($task->employee_status === 'done') {
                $task->employee_done_at ??= now();
                // R (actual delivery) anchors here too, so S (delay-to-client)
                // and T (delay-to-task) compute the instant the engineer marks
                // done — managers see the delay BEFORE approving. ??= so a
                // manager's manual R is never clobbered; complete() later keeps
                // this same R (its own `?? now()` is a no-op once set). Because
                // manual_override_finish is a scheduleFields watcher, this save
                // also recomputes the assignee chain (S persisted, T live).
                $task->manual_override_finish ??= now();
            } else {
                // Reopened (or not yet done): drop BOTH reminder anchors so a
                // later re-done starts a clean cycle. Clearing coordination_-
                // notified_at too is essential — the command anchors on
                // (coordination_notified_at ?? employee_done_at), so a stale
                // notified-at from a previous done-cycle would otherwise pre-empt
                // the fresh employee_done_at and nag managers prematurely.
                $task->employee_done_at = null;
                $task->coordination_notified_at = null;
            }
        });

        // expected_hours stores *client-promised* hours (TSR.expect_hours × priority).
        // case/LOD/area do not enter this number — they only scale the actual work
        // the assignee performs, which TaskScheduler applies separately for Q.
        static::creating(function (WorkflowTask $task) {
            if ($task->tsr_id && $task->expected_hours === null) {
                $base = (float) (optional(Tsr::find($task->tsr_id))->expect_hours ?? 0);
                if ($base > 0) {
                    $task->setRelation('workflow', $task->workflow()->with('project.client')->first());
                    $task->expected_hours = app(FactorCalculator::class)->clientHours($base, $task);
                }
            }
        });

        // Recalc expected_hours when `case` or `tsr_id` changes, UNLESS the
        // user is explicitly overriding expected_hours in the same save
        // (manual override wins).
        static::updating(function (WorkflowTask $task) {
            $factorInputsChanged = $task->isDirty('case') || $task->isDirty('tsr_id');
            $userOverrideHours   = $task->isDirty('expected_hours');

            if ($factorInputsChanged && ! $userOverrideHours && $task->tsr_id) {
                // Recompute unconditionally — including base 0. Re-pointing a
                // task to a zero-hour TSR must set K = 0, not leave the previous
                // TSR's K stale (the client would keep being billed the old hours).
                $base = (float) (optional(Tsr::find($task->tsr_id))->expect_hours ?? 0);
                $task->setRelation('workflow', $task->workflow()->with('project.client')->first());
                $task->expected_hours = app(FactorCalculator::class)->clientHours($base, $task);
            }
        });

        // Whenever the parent's hours change, re-slice every subtask so the
        // sum stays equal to the parent.
        static::updated(function (WorkflowTask $task) {
            if ($task->wasChanged('expected_hours') && $task->subtasks()->exists()) {
                Subtask::rebalanceFor($task->id);
            }
        });

        // The TSR catalog is the source of truth for subtasks. Whenever a
        // main task is created with a TSR that has subtask-kind TSRs
        // registered under it, materialize those subtasks automatically.
        // Engineers/admins never add subtasks by hand in the workflow.
        static::created(function (WorkflowTask $task) {
            if ($task->tsr_id) {
                // Match the parent's current status: if the parent is
                // already in_progress / open when the subtask spawns
                // (e.g. mid-workflow append), the subtask should join
                // it at the same level, not sit locked behind nothing.
                $parentLive = in_array($task->status, ['open', 'in_progress'], true);
                $subStatus  = $parentLive ? 'open' : 'locked';

                $subtaskTsrs = Tsr::where('parent_tsr_id', $task->tsr_id)
                    ->where('kind', 'subtask')
                    ->orderBy('name')
                    ->get();
                foreach ($subtaskTsrs as $i => $stsr) {
                    Subtask::create([
                        'task_id' => $task->id,
                        'tsr_id'  => $stsr->id,
                        'name'    => $stsr->name,
                        'order'   => $i,
                        'status'  => $subStatus,
                    ]);
                }

                // A phase that owns subtasks is never assigned to one engineer —
                // assignment lives on the subtasks. Clear any assignee that came
                // in with the create (rework/manual), so the invariant holds
                // regardless of how the task was made.
                if ($subtaskTsrs->isNotEmpty() && $task->assigned_to !== null) {
                    $task->assigned_to = null;
                    $task->saveQuietly();
                }
            }

            // Accounting work (TSR method 'accounting' — e.g. 2nd/3ird Payment)
            // belongs to the accountant: auto-assign it on creation when it has
            // no owner. saveQuietly here; the create's `saved` hook then notifies
            // the accountant and schedules it.
            if ($task->assigned_to === null && strcasecmp((string) optional(Tsr::find($task->tsr_id))->method, 'accounting') === 0) {
                $acct = User::where('role', 'accountant')
                    ->orWhereHas('secondaryRoles', fn ($q) => $q->where('role', 'accountant'))
                    ->first();
                if ($acct) {
                    $task->assigned_to   = $acct->id;
                    $task->assigned_date = $task->assigned_date ?: now()->toDateString();
                    $task->saveQuietly();
                }
            }

            // A workflow that's already past `pending` won't re-run
            // Workflow::start(). Without this, a task appended mid-workflow
            // sits forever in `locked` even when nothing is gating it.
            $workflow = $task->workflow()->first();
            if ($workflow && $workflow->status !== 'pending') {
                $task->openIfReady();
            }

            // Phase 7 — Won Contract pct → auto-create payment.
            // When a task's TSR name encodes a percentage (e.g. "Won Contract
            // - 33", "Won Contract - 66", "Won Contract - 100"), and the
            // project has a contract_value set, materialise the payment row
            // immediately so the accountant doesn't have to type the same
            // number the contract already specifies. Idempotent: skipped if
            // a payment with the same label already exists.
            $task->autoCreateContractPayment();
        });

        static::saved(function (WorkflowTask $task) {
            $changes = array_keys($task->getChanges());

            // Phase 9 — ping admin/PM the moment the engineer (or, for
            // payment tasks, the accountant via the WorkflowTaskController
            // carve-out) marks employee_status='done' but the task's own
            // workflow status is still open/in_progress. Without this the
            // row sits silently waiting for someone to click "Mark phase
            // done", blocking everything downstream in the DAG.
            $employeeJustDone = in_array('employee_status', $changes, true)
                && $task->employee_status === 'done'
                && in_array($task->status, ['open', 'in_progress'], true);
            if ($employeeJustDone) {
                $task->notifyReadyToClose();
            }

            // Two distinct notifications fire off assigned_to changes:
            //   1. TaskAssignedNotification — "you just got this task,
            //      regardless of state." Fires any time the assignee
            //      flips to a new non-null user, even on a locked task.
            //   2. TaskOpenedNotification — "this task is ready to work."
            //      Fires only when status is 'open'. notifyAssignee()
            //      owns this branch.
            // On INSERT, getChanges() comes back empty even though
            // assigned_to was just persisted, so use wasRecentlyCreated.
            $assignedToChanged = in_array('assigned_to', $changes, true)
                || ($task->wasRecentlyCreated && $task->assigned_to);

            if ($assignedToChanged && $task->assigned_to) {
                $task->notifyNewlyAssigned();
            }

            if (in_array('assigned_to', $changes, true)
                && $task->status === 'open'
                && $task->assigned_to) {
                $task->notifyAssignee();
            }

            $scheduleFields = [
                'assigned_to', 'tsr_id', 'assigned_date', 'expected_hours',
                'employee_hours_factor', 'manual_override_finish',
            ];

            // On INSERT, Eloquent's getChanges() comes back empty even though
            // every fillable attribute was just persisted — so the
            // schedule-field intersection always misses and P/Q/S would never
            // compute for a freshly created task. Force a recompute the first
            // time around so a task created with assigned_to/assigned_date/
            // tsr_id in one shot lands with its chain populated.
            if (! $task->wasRecentlyCreated && ! array_intersect($scheduleFields, $changes)) {
                return;
            }

            $scheduler = TaskScheduler::fromConfig();
            $scheduler->recompute($task);

            // When the task moves between engineers (A → B), BOTH queues
            // need a recompute: B has a new entry in their chain, but A has
            // a hole — their downstream tasks' Q values were calculated
            // assuming this row was still in front of them.
            $oldAssignee = $task->getOriginal('assigned_to');
            if ($oldAssignee && (int) $oldAssignee !== (int) $task->assigned_to) {
                $scheduler->recomputeAssigneeQueue((int) $oldAssignee);
            }

            if ($task->assigned_to) {
                $scheduler->recomputeAssigneeQueue($task->assigned_to);
            }
        });

        // Spawned reworks are meaningless without their origin. Deleting an
        // original task would otherwise SET NULL its reworks' reworked_from_id
        // (the FK rule), leaving live, still-assigned orphan tasks with no
        // lineage — so cascade the cleanup here. (Chains are blocked, so a
        // rework never has its own reworks.)
        static::deleting(function (WorkflowTask $task) {
            $task->reworks()->each(fn (WorkflowTask $rework) => $rework->delete());
        });
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(Subtask::class, 'task_id')->orderBy('order');
    }

    /**
     * The original task this row is a rework of. Set when an edit/redesign
     * case-change request is approved — the approval spawns a NEW task rather
     * than mutating the original, so the engineer earns separate KPI for the
     * re-do. Null for ordinary (non-rework) tasks.
     */
    public function reworkedFrom(): BelongsTo
    {
        return $this->belongsTo(WorkflowTask::class, 'reworked_from_id');
    }

    /** Rework tasks spawned off this one (inverse of {@see reworkedFrom}). */
    public function reworks(): HasMany
    {
        return $this->hasMany(WorkflowTask::class, 'reworked_from_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function tsr(): BelongsTo
    {
        return $this->belongsTo(Tsr::class);
    }

    public function caseRequests(): HasMany
    {
        return $this->hasMany(TaskCaseRequest::class, 'task_id')->latest();
    }

    public function prerequisites(): BelongsToMany
    {
        return $this->belongsToMany(
            WorkflowTask::class,
            'workflow_task_dependencies',
            'task_id',
            'depends_on_task_id'
        );
    }

    public function dependents(): BelongsToMany
    {
        return $this->belongsToMany(
            WorkflowTask::class,
            'workflow_task_dependencies',
            'depends_on_task_id',
            'task_id'
        );
    }

    /**
     * Ready when every gating task is done. Two regimes:
     *
     * - Explicit DAG: if this task has any `prerequisites` rows, those rows
     *   are the *only* gate — pure DAG semantics, parallel branches allowed.
     * - Sequential fallback: if no explicit prereqs are configured, treat the
     *   immediately-previous task (by `order`, then `id`) in the same workflow
     *   as an implicit prereq. This is what callers expect for workflows
     *   composed by hand on /projects-page/{id} without a DAG template — they
     *   read top-to-bottom and the next row should open when the previous is
     *   marked done.
     */
    public function isReady(): bool
    {
        // "Settled" statuses count as the prereq being out of the way: done
        // (work completed) and skipped (work explicitly bypassed). Without
        // including skipped here, marking a task `skipped` permanently
        // wedges everything downstream of it in `locked`.
        $settled = ['done', 'skipped'];

        // Explicit DAG (template-wired prerequisites). A `skipped` prerequisite
        // is TRANSPARENT, not "settled": the dependent inherits the skipped
        // task's OWN prerequisites instead of treating it as cleared. So
        // disabling a task in the middle of a DAG does NOT open its successors
        // immediately — they still wait for the real work above the disabled
        // task to be approved (done). See prerequisitesClear().
        if ($this->prerequisites()->exists()) {
            return $this->prerequisitesClear($this->prerequisites()->get());
        }

        // A `skipped` task is TRANSPARENT to the chain: readiness looks THROUGH
        // it to the nearest real predecessor. Without whereNotIn('skipped'),
        // disabling a still-locked future task would make the row after it
        // immediately "ready" (its previous = the skipped row, which counts as
        // settled) and open ahead of the actual current work. Skipping over
        // skipped rows means the next row only opens when its real predecessor
        // is done — exactly the "open the one after the disabled task" behaviour.
        $previous = static::where('workflow_id', $this->workflow_id)
            ->where('id', '!=', $this->id)
            ->whereNotIn('status', ['skipped'])
            ->where(function ($q) {
                $q->where('order', '<', $this->order)
                  ->orWhere(function ($q) {
                      $q->where('order', $this->order)->where('id', '<', $this->id);
                  });
            })
            ->orderByDesc('order')
            ->orderByDesc('id')
            ->first();

        return ! $previous || in_array($previous->status, $settled, true);
    }

    /**
     * DAG readiness: every prerequisite must be CLEARED. A `done` prereq clears.
     * A `skipped` prereq is TRANSPARENT — we recurse into ITS prerequisites, so
     * a disabled task hands its gate to the dependent rather than acting as a
     * free pass. Any locked/open/in_progress prereq blocks. `$seen` guards
     * against dependency cycles.
     */
    protected function prerequisitesClear($prereqs, array $seen = []): bool
    {
        foreach ($prereqs as $p) {
            if ($p->status === 'done') {
                continue;
            }
            if ($p->status === 'skipped') {
                if (in_array($p->id, $seen, true)) {
                    continue;
                }
                $seen[] = $p->id;
                if (! $this->prerequisitesClear($p->prerequisites()->get(), $seen)) {
                    return false;
                }
                continue;
            }

            return false; // locked / open / in_progress prerequisite still pending
        }

        return true;
    }

    /**
     * Is the owning project currently paused? Hold freezes the whole project,
     * so no task may open, start, or complete while it holds — otherwise a
     * mid-hold template re-sync (which opens newly-added tasks) or a stray
     * "Mark done" click would defeat the pause. Lazy-loads workflow.project.
     */
    public function projectOnHold(): bool
    {
        $project = $this->workflow?->project;
        return ($project?->status ?? null) === 'hold';
    }

    public function openIfReady(): bool
    {
        if ($this->status !== 'locked') {
            return false;
        }
        // A held project stays frozen — don't auto-open tasks (e.g. ones added
        // by a template re-sync mid-hold). They open normally once resumed.
        if ($this->projectOnHold()) {
            return false;
        }
        if (! $this->isReady()) {
            return false;
        }
        $this->update([
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $this->notifyAssignee();
        $this->notifyAccountantIfFinancial();

        // If this task has subtasks, advance to in_progress and open every
        // subtask (which notifies each subtask's assignee). The phase only
        // finishes when admin/PM clicks "Mark done".
        $subs = $this->subtasks()->where('status', 'locked')->get();
        if ($subs->isNotEmpty()) {
            $this->update([
                'status'     => 'in_progress',
                'started_at' => $this->started_at ?? now(),
            ]);

            foreach ($subs as $sub) {
                $sub->open();
            }
        } else {
            // No subtasks → AUTO-START the leaf task. There is no manual "Start"
            // button anymore: approving the previous task flows straight into
            // the next one (and the workflow's first task starts the moment the
            // project gets a start_date). The phase still only closes when
            // admin/PM approve it.
            $this->update([
                'status'     => 'in_progress',
                'started_at' => $this->started_at ?? now(),
            ]);
        }

        return true;
    }

    /**
     * Send a TaskOpenedNotification to the current assignee, if any.
     */
    public function notifyAssignee(): void
    {
        if (! $this->assigned_to || $this->status !== 'open') {
            return;
        }

        $user = $this->assignee()->first();
        if (! $user) return;

        $this->loadMissing(['workflow.project.client']);
        Notification::send($user, new TaskOpenedNotification($this));
    }

    /**
     * Decides if this task should also ping the accountant when it opens.
     * Payment-related tasks (instalment follow-ups, contract milestones)
     * need the accountant in the loop so they chase the money and record
     * the receipt on /payments-page when it lands. Matches by TSR name
     * containing "payment" (case-insensitive) OR TSR method = 'Finance' /
     * 'accounting' (Finance covers Won Contract / Won Tender / Upgrade
     * Contract; accounting covers the payment-milestone TSRs).
     */
    public function isFinancialTask(): bool
    {
        $tsr = $this->tsr ?? $this->tsr()->first();
        if (! $tsr) return false;

        if (in_array(strtolower((string) $tsr->method), ['finance', 'accounting'], true)) {
            return true;
        }
        return str_contains(strtolower((string) $tsr->name), 'payment');
    }

    /**
     * Notify everyone with canManagePayments (accountant + admin + PM) that
     * a payment-tied task just opened. Engineers/freelancers don't get this
     * — they already get the normal TaskOpenedNotification if they're the
     * assignee. The payload's kind=payment_ready routes the bell click to
     * /payments-page so the accountant lands directly on the ledger.
     */
    public function notifyAccountantIfFinancial(): void
    {
        if ($this->status !== 'open' || ! $this->isFinancialTask()) {
            return;
        }

        $this->loadMissing(['workflow.project.client', 'tsr']);

        $recipients = \App\Models\User::where('role', 'accountant')
            ->orWhereHas('secondaryRoles', fn ($q) => $q->where('role', 'accountant'))
            ->get();

        if ($recipients->isEmpty()) return;

        Notification::send($recipients, new PaymentTaskOpenedNotification($this));
    }

    /**
     * Phase 7 — Won Contract → auto-create a payment row priced from the
     * project's contract_value × the percentage encoded in the TSR name.
     *
     * Triggered from the `created` hook. Idempotent: a project already
     * carrying a payment with the same label is left alone (avoids dupes
     * on syncFromTemplate-driven repeat creation).
     *
     * If contract_value is null, this is a no-op — the accountant falls
     * back to the manual entry path. Same goes for TSRs whose names don't
     * match the "X%" pattern; only the "Won Contract - NN" family auto-
     * generates.
     */
    public function autoCreateContractPayment(): void
    {
        $tsr = $this->tsr ?? $this->tsr()->first();
        if (! $tsr) return;
        if (strcasecmp((string) $tsr->method, 'Finance') !== 0) return;

        // Extract a percentage from the TSR name. Matches "Won Contract -
        // 33", "Won Contract - 66 ", etc. — robust to trailing space.
        if (! preg_match('/(\d{1,3})\s*$/', (string) $tsr->name, $m)) return;
        $pct = (int) $m[1];
        if ($pct < 1 || $pct > 100) return;

        $project = $this->workflow?->project ?? $this->workflow()->with('project')->first()?->project;
        if (! $project) return;
        $contractValue = (float) ($project->contract_value ?? 0);
        if ($contractValue <= 0) return;

        // Idempotency fast-path: skip if a payment with the same label already
        // exists for this project (template sync / re-applied template).
        if (\App\Models\Payment::where('project_id', $project->id)->where('label', $tsr->name)->exists()) {
            return;
        }

        // Serialize concurrent template applies: lock the project row, then
        // re-check existence inside the transaction so a second concurrent
        // attempt sees the first-committed instalment and bails (a companion
        // DB unique index on (project_id,label) is the hard backstop).
        DB::transaction(function () use ($project, $tsr, $contractValue, $pct) {
            \App\Models\Project::whereKey($project->id)->lockForUpdate()->first();

            if (\App\Models\Payment::where('project_id', $project->id)->where('label', $tsr->name)->exists()) {
                return;
            }

            \App\Models\Payment::create([
                'project_id'   => $project->id,
                'label'        => $tsr->name,
                'amount'       => round($contractValue * $pct / 100, 2),
                'currency'     => $project->currency ?? 'OMR',
                'vat_rate'     => 5,  // Oman default; accountant can adjust before receiving
                'sort_order'   => (int) \App\Models\Payment::where('project_id', $project->id)->max('sort_order') + 1,
                'notes'        => "Auto-generated from contract_value × {$pct}%.",
            ]);
        });
    }

    /**
     * Phase 9 — admin/PM "you have a task ready to close" ping. Sent when
     * employee_status hits 'done' on a task whose own status is still
     * open/in_progress. Whoever holds admin or PM (primary or secondary
     * role) gets the notification — that's the same audience the
     * "Mark phase done" button is gated to.
     */
    public function notifyReadyToClose(): void
    {
        $this->loadMissing(['workflow.project.client', 'tsr']);

        $recipients = \App\Models\User::query()
            ->where(function ($q) {
                $q->whereIn('role', ['admin', 'pm'])
                  ->orWhereHas('secondaryRoles', fn ($r) => $r->whereIn('role', ['admin', 'pm']));
            })
            ->get();

        if ($recipients->isEmpty()) return;

        Notification::send($recipients, new TaskReadyToCloseNotification($this));
    }

    /**
     * Ping the engineer the moment they're put on a task, even if the task
     * isn't ready to start yet. Distinct from notifyAssignee(), which is
     * the "ready to work" signal — this is the "this just landed on your
     * queue" signal so they can triage / object early.
     */
    public function notifyNewlyAssigned(): void
    {
        if (! $this->assigned_to) {
            return;
        }
        $user = $this->assignee()->first();
        if (! $user) return;

        $this->loadMissing(['workflow.project.client']);
        Notification::send($user, new TaskAssignedNotification($this));
    }

    public function start(): void
    {
        if ($this->status !== 'open') {
            return;
        }
        if ($this->projectOnHold()) {
            throw new \DomainException('This project is on hold — resume it before working its tasks.');
        }
        $this->update([
            'status' => 'in_progress',
            'started_at' => $this->started_at ?? now(),
        ]);
    }

    public function complete(): void
    {
        if ($this->status === 'done') {
            return;
        }

        // A held project is frozen: completing a task here would let the
        // cascade advance (and could even finish the workflow → flip the
        // project to done), orphaning the hold snapshots. Block it.
        if ($this->projectOnHold()) {
            throw new \DomainException('This project is on hold — resume it before completing tasks.');
        }

        // A phase only finishes after every subtask under it is done.
        // Subtasks ARE the work; the phase is just their container.
        $pendingSub = $this->subtasks()
            ->whereIn('status', ['locked', 'open', 'in_progress'])
            ->count();
        if ($pendingSub > 0) {
            throw new \DomainException(
                "Can't mark this task done — {$pendingSub} subtask(s) are still open. Finish them first."
            );
        }

        DB::transaction(function () {
            $this->update([
                'status' => 'done',
                'started_at' => $this->started_at ?? now(),
                'completed_at' => now(),
                // R (actual delivery) auto-stamps the moment admin/PM approve the
                // completion, unless they already set a manual override. S
                // (delay-to-client) and T (delay-to-task) then compute live off it
                // without anyone having to type R by hand.
                'manual_override_finish' => $this->manual_override_finish ?? now(),
            ]);

            // Cascade open. Iterate every locked task in the workflow rather
            // than just `dependents()` so the sequential-fallback regime in
            // isReady() (workflows with no explicit DAG, like ones built by
            // hand on /projects-page/{id}) actually advances when the gating
            // previous-by-order task lands. DAG workflows are unaffected —
            // openIfReady honors the explicit prereqs.
            //
            // Iterate in workflow order so the sequential fallback can chain
            // forward. Without orderBy, DB-default order may evaluate later
            // tasks before their gating predecessor, leaving them locked.
            $siblings = $this->workflow?->tasks()
                ->where('status', 'locked')
                ->orderBy('order')
                ->orderBy('id')
                ->get() ?? collect();
            foreach ($siblings as $sibling) {
                $sibling->openIfReady();
            }

            $this->workflow?->refreshCompletion();
        });
    }

    /**
     * Disable this task for THIS project only — a per-workflow "skip" that
     * never touches the source template (templates live in their own tables).
     * The task drops out of the flow, the scheduler queue, and the coordination
     * board (all of which already treat `skipped` as settled), and the cascade
     * opens whatever comes next: isReady() looks THROUGH skipped rows to the
     * nearest real predecessor, so the row after this one opens only once its
     * actual predecessor is done — never prematurely.
     *
     * A phase that owns subtasks disables its (unsettled) subtasks too — they
     * ARE the work. Already-settled rows (done/skipped) are left as history.
     * Reversible via unskip().
     */
    public function skip(): void
    {
        if (in_array($this->status, ['done', 'skipped'], true)) {
            return;
        }

        $assignees = [$this->assigned_to];

        DB::transaction(function () use (&$assignees) {
            foreach ($this->subtasks()->whereNotIn('status', ['done', 'skipped'])->get() as $sub) {
                $assignees[] = $sub->assigned_to;
                $sub->status = 'skipped';
                $sub->saveQuietly();
            }

            $this->status = 'skipped';
            $this->saveQuietly();

            // Advance the flow past the now-disabled row (same cascade shape as
            // complete()). openIfReady() re-checks each locked sibling against
            // its nearest non-skipped predecessor.
            $siblings = $this->workflow?->tasks()
                ->where('status', 'locked')
                ->orderBy('order')
                ->orderBy('id')
                ->get() ?? collect();
            foreach ($siblings as $sibling) {
                $sibling->openIfReady();
            }

            $this->workflow?->refreshCompletion();
        });

        // Re-flow P/Q/S for everyone who lost work here — skipped rows are
        // excluded from the queue chain, so their other tasks shift earlier.
        foreach (array_unique(array_filter($assignees)) as $userId) {
            TaskScheduler::fromConfig()->recomputeAssigneeQueue((int) $userId);
        }
    }

    /**
     * Re-enable a previously skipped task: back to `locked`, then re-evaluate.
     * openIfReady() opens it (and its subtasks) when its predecessor is settled,
     * otherwise it waits its turn like any locked task. The source template is,
     * again, never involved.
     */
    public function unskip(): void
    {
        if ($this->status !== 'skipped') {
            return;
        }

        DB::transaction(function () {
            foreach ($this->subtasks()->where('status', 'skipped')->get() as $sub) {
                $sub->status = 'locked';
                $sub->saveQuietly();
            }

            $this->status = 'locked';
            $this->saveQuietly();

            $this->openIfReady();
            $this->workflow?->refreshCompletion();
        });

        if ($this->assigned_to) {
            TaskScheduler::fromConfig()->recomputeAssigneeQueue((int) $this->assigned_to);
        }
    }
}
