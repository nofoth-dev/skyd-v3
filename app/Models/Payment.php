<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    protected $fillable = [
        'project_id',
        'label',
        'amount',
        'received_amount',     // partial-payment support; null = full received
        'currency',
        'payment_method',      // cash / bank / cheque / card / other
        'reference_number',    // wire ref, cheque number, txn id
        'receipt_number',      // receipt issued to client
        'vat_rate',            // percent, default 5 in Oman
        'due_date',
        'received_at',
        'received_by_user_id',
        'last_edited_by_user_id',
        'notes',
        'sort_order',
    ];

    protected $casts = [
        'amount'          => 'decimal:2',
        'received_amount' => 'decimal:2',
        'vat_rate'        => 'decimal:2',
        'due_date'        => 'date',
        'received_at'     => 'datetime',
        'sort_order'      => 'integer',
    ];

    protected static function booted(): void
    {
        // When an instalment is marked received, auto-close the matching open
        // financial workflow task (the payment-milestone phase the accountant
        // was chasing) so the project advances without a separate manual "Mark
        // phase done". Covers BOTH paths that stamp received_at: the quick
        // markReceived button and the form PATCH in PaymentController::update.
        //
        // One-directional: clearing received_at (un-receiving, a correction)
        // never re-opens a phase — reversing a settled workflow from the ledger
        // would be destructive. Best-effort + isolated (see the helper): a held
        // project or any workflow-side error must NEVER roll back the money write.
        static::updated(function (Payment $payment) {
            if (! $payment->wasChanged('received_at')) {
                return;
            }
            // Only the null → received transition. getOriginal() still reflects
            // the pre-save value inside the `updated` event (syncOriginal runs
            // after), so a non-null original means it was already received.
            if ($payment->getOriginal('received_at') !== null) {
                return;
            }
            if ($payment->received_at === null) {
                return; // this change cleared receipt, not set it
            }
            $payment->closeMatchingFinancialTask();
        });
    }

    /**
     * Best-effort: close the open financial workflow task this instalment
     * settles. Matched by normalized name equality (lowercase + trimmed +
     * collapsed whitespace) between the payment `label` and the task's TSR
     * name — conservative on purpose. The auto-created "Won Contract - NN"
     * payments carry label === tsr.name so they match exactly; manual
     * instalments match when the accountant names them after the milestone.
     * No fuzzy "only one open → close it" guess: completing the WRONG phase
     * is worse than leaving it for manual closure.
     *
     * Guards (every one keeps the money write sacred):
     *   - Whole body in try/catch(\Throwable) → no workflow-side error ever
     *     rolls back the receipt.
     *   - Hold read FRESH (never a cached relation) → a held project can't be
     *     advanced from the ledger even if its status was hydrated pre-hold.
     *   - FULL receipt only → a partial receipt (received_amount < amount) is a
     *     first-class state; the phase stays open until the balance lands.
     *   - UNIQUE match only → if a label matches >1 open financial task (a
     *     re-applied template, or a rework that inherits the TSR name), close
     *     none and report() for manual resolution rather than fanning out.
     */
    public function closeMatchingFinancialTask(): void
    {
        try {
            $projectId = $this->project_id;
            if (! $projectId) {
                return;
            }
            // Fresh, unambiguous hold check — a stale cached `project` relation
            // must not be able to defeat the guard.
            if (Project::whereKey($projectId)->value('status') === 'hold') {
                return;
            }

            // Only a full receipt settles the milestone. effectiveReceivedAmount
            // falls back to `amount` when received_amount is null (the quick
            // "mark received" button = full), so partials only arise via the
            // form path that types a smaller received_amount.
            if ($this->effectiveReceivedAmount() + 0.001 < (float) $this->amount) {
                return;
            }

            $label = $this->normalizeLabel($this->label);
            if ($label === '') {
                return;
            }

            $tasks = WorkflowTask::query()
                ->whereHas('workflow', fn ($q) => $q->where('project_id', $projectId))
                ->whereIn('status', ['open', 'in_progress'])
                ->with(['tsr', 'workflow.project'])
                ->get()
                ->filter(fn (WorkflowTask $t) => $t->isFinancialTask()
                    && $this->normalizeLabel($t->tsr->name ?? $t->name) === $label)
                ->values();

            // Ambiguity defers to manual closure — never guess which phase, but
            // flag it so the milestone doesn't stall silently on the board.
            if ($tasks->count() > 1) {
                report(new \RuntimeException(
                    "Payment #{$this->id} ('{$this->label}') matched {$tasks->count()} open "
                    . "financial tasks in project {$projectId}; auto-close skipped for manual resolution."
                ));
                $this->notifyUnmatchedReceipt($projectId);
                return;
            }

            $task = $tasks->first();
            if (! $task) {
                // No label match. If the project still has an OPEN financial
                // milestone, the receipt almost certainly belongs to it — ping
                // the accountant + managers to close it by hand so it never
                // stalls hidden on the coordination board (the original bug).
                $this->notifyUnmatchedReceipt($projectId);
                return;
            }

            // Complete FIRST: it throws on a held project / a phase with open
            // subtasks (both guarded/rare here) — completing before stamping
            // employee_status means a throw leaves NO half-applied state. Once
            // the phase is done, mark the accountant's part done too (quietly:
            // status is already 'done', so no "ready to close" ping fires).
            $task->complete();
            if ($task->employee_status !== 'done') {
                $task->employee_status = 'done';
                $task->saveQuietly();
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Ping the accountant + admin/PM that a receipt landed but couldn't
     * auto-close a milestone — only when the project actually still has an
     * OPEN financial milestone (otherwise it's a plain ad-hoc receipt with no
     * phase to chase, and a notification would be noise). Routes the bell to
     * the project detail where "Mark phase done" lives.
     */
    private function notifyUnmatchedReceipt(int $projectId): void
    {
        $hasOpenFinancialTask = WorkflowTask::query()
            ->whereHas('workflow', fn ($q) => $q->where('project_id', $projectId))
            ->whereIn('status', ['open', 'in_progress'])
            ->with('tsr')
            ->get()
            ->contains(fn (WorkflowTask $t) => $t->isFinancialTask());

        if (! $hasOpenFinancialTask) {
            return;
        }

        $project = Project::with('client:id,name')->find($projectId);
        if (! $project) {
            return;
        }

        $recipients = \App\Models\User::query()
            ->where(function ($q) {
                $q->whereIn('role', ['accountant', 'admin', 'pm'])
                  ->orWhereHas('secondaryRoles', fn ($r) => $r->whereIn('role', ['accountant', 'admin', 'pm']));
            })
            ->get();

        if ($recipients->isEmpty()) {
            return;
        }

        \Illuminate\Support\Facades\Notification::send(
            $recipients,
            new \App\Notifications\PaymentUnmatchedReceiptNotification($this, $project)
        );
    }

    private function normalizeLabel(?string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower((string) $value)));
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }

    public function isReceived(): bool
    {
        return $this->received_at !== null;
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(PaymentAdjustment::class)->orderBy('id');
    }

    /**
     * The amount the accountant actually collected (Phase 1's
     * received_amount column for partial payments). Falls back to `amount`
     * when null: the old behaviour was "marking received = received the
     * full instalment", so absent received_amount means full receipt.
     */
    public function effectiveReceivedAmount(): float
    {
        if ($this->received_at === null) {
            return 0.0;
        }
        return (float) ($this->received_amount ?? $this->amount);
    }

    /**
     * VAT-aware split: gross is what's on `amount` (assumed VAT-inclusive),
     * VAT is the embedded tax, net is what the firm actually keeps before
     * tax. Used by the portfolio totals + the VAT report.
     */
    public function vatBreakdown(): array
    {
        $gross = (float) $this->amount;
        $rate  = (float) ($this->vat_rate ?? 0);
        if ($rate <= 0) {
            return ['gross' => $gross, 'vat' => 0.0, 'net' => $gross];
        }
        // Treat `amount` as VAT-inclusive: net = gross / (1 + rate/100).
        $net = round($gross / (1 + $rate / 100), 2);
        $vat = round($gross - $net, 2);
        return ['gross' => $gross, 'vat' => $vat, 'net' => $net];
    }

    /**
     * Overdue when the due date has passed and we haven't received it yet.
     * Drives the "Overdue: N" portfolio card + AR aging buckets.
     */
    public function isOverdue(): bool
    {
        // Past due only once the due DAY has fully elapsed — an instalment due
        // today still has until end of day, so it isn't overdue yet. Keeps the
        // Overdue tile, the row badge and the AR aging buckets consistent (a
        // due-today row reads "Not yet due" with daysOverdue 0, not "overdue +0").
        return $this->due_date !== null
            && $this->received_at === null
            && $this->due_date->startOfDay()->lt(now()->startOfDay());
    }

    /**
     * Days past due for AR aging buckets. Negative when not yet due,
     * positive when overdue, null when not applicable (already received
     * or no due date).
     */
    public function daysOverdue(): ?int
    {
        if ($this->due_date === null || $this->received_at !== null) {
            return null;
        }
        // Day-granularity whole-day difference, so a same-day due date is 0
        // (not a truncated intraday fraction) and aligns with isOverdue().
        return (int) $this->due_date->startOfDay()->diffInDays(now()->startOfDay(), false);
    }
}
