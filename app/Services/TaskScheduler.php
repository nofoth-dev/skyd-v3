<?php

namespace App\Services;

use App\Models\Subtask;
use App\Models\WorkflowTask;
use Carbon\CarbonImmutable;

class TaskScheduler
{
    public function __construct(
        public WorkingHoursCalendar $calendar,
        public FactorCalculator $factor,
    ) {}

    public static function fromConfig(): self
    {
        return new self(WorkingHoursCalendar::fromConfig(), app(FactorCalculator::class));
    }

    /**
     * Column P: client-facing expected finish from assigned_date + expected_hours.
     * expected_hours is already the client-promised value (case × priority, no LOD/area),
     * so this date is fixed against project complexity changes — only priority can move it.
     */
    public function clientExpectedFinish(WorkflowTask $task): ?CarbonImmutable
    {
        $start = $task->assigned_date ? CarbonImmutable::parse($task->assigned_date)->setTime(
            $this->calendar->startHour, 0
        ) : null;

        $hours = (float) ($task->expected_hours ?? 0);

        if (! $start || $hours <= 0) {
            return null;
        }

        return $this->calendar->addWorkingHours($start, $hours);
    }

    /**
     * Column Q: chained per-employee expected finish.
     * Start point = previous task's manual_override_finish ?? previous task's
     * actual_expected_finish ?? evaluation_start.
     * If method = 'Resp' the task consumes no time and Q = start.
     * Uses *actual* effort hours (real-effort base × case × priority × LOD ×
     * area × employee) — the firm's true labour estimate, which can differ
     * sharply from the client-billed hours for "phase" TSRs. See
     * {@see FactorCalculator::actualHours()}.
     */
    public function employeeExpectedFinish(WorkflowTask $task): ?CarbonImmutable
    {
        if (! $task->assigned_to) {
            return null;
        }

        $previous = $this->previousAssigneeTask($task);

        $start = $previous?->manual_override_finish
            ?: $previous?->actual_expected_finish
            ?: config('scheduling.evaluation_start');

        $start = CarbonImmutable::parse($start);

        // Q must never begin before the task was actually assigned. Without this
        // floor the first task in an engineer's queue anchors to the fixed
        // evaluation_start and can land *before* its own assigned date (e.g. a
        // task assigned in June whose Q computes from the May evaluation_start).
        // Taking the later of (previous finish | evaluation_start) and the
        // assigned date also keeps mid-queue tasks honest: an engineer can't
        // start a task before it has been handed to them, even if they cleared
        // the previous one earlier.
        if ($task->assigned_date) {
            $assignedStart = CarbonImmutable::parse($task->assigned_date)
                ->setTime($this->calendar->startHour, 0);
            if ($assignedStart->greaterThan($start)) {
                $start = $assignedStart;
            }
        }

        $method = $task->tsr?->method;
        if ($method === 'Resp') {
            return $this->calendar->snap($start);
        }

        // Real-effort hours: actual_hours-based when the TSR carries one, else
        // the client-promised K (historical fallback). The per-engineer factor
        // is layered on top here.
        // Round ONCE over the full product (incl. the per-engineer factor) so
        // the hours fed into Q match the Actual h shown on the sheet exactly.
        $hours = round(
            $this->factor->actualHoursRaw($task) * (float) ($task->employee_hours_factor ?? 1),
            2
        );
        if ($hours <= 0) {
            return $this->calendar->snap($start);
        }

        return $this->calendar->addWorkingHours($start, $hours);
    }

    /**
     * Column T (Delay to Task): ratio of how late the assignee finished relative
     * to the task's own size.
     *
     *   T = (R - Q) / L * hoursPerDay
     *
     * R = actual delivery (manual_override_finish), Q = computed expected
     * finish (actual_expected_finish), L = expected_hours. Returns null when
     * R is missing (task not delivered yet) or the TSR's method is
     * "Client Meeting" — those don't represent measurable work.
     * Result is a fraction: 1.0 = one full task-length late, -0.5 = half early.
     */
    public function delayToTaskRatio(WorkflowTask $task): ?float
    {
        if ($task->tsr?->method === 'Client Meeting') {
            return null;
        }

        $actual   = $task->manual_override_finish;
        $expected = $task->actual_expected_finish ?: $this->employeeExpectedFinish($task);
        $hours    = (float) ($task->expected_hours ?? 0);

        if (! $actual || ! $expected || $hours <= 0) {
            return null;
        }

        $a = CarbonImmutable::parse($actual);
        $e = CarbonImmutable::parse($expected);

        // (R - Q) in days, then × hoursPerDay / L. Matches the sheet's
        // serial-arithmetic formula `(R-Q)/L*8`.
        $diffDays = ($a->getTimestamp() - $e->getTimestamp()) / 86400.0;

        return round($diffDays * $this->calendar->hoursPerDay() / $hours, 4);
    }

    /**
     * Column S: working-day delay between client expected (P) and actual (R || Q).
     */
    public function delayWorkingDays(WorkflowTask $task): ?int
    {
        $clientExpected = $task->client_expected_finish ?: $this->clientExpectedFinish($task);
        $actual         = $task->manual_override_finish
            ?: ($task->actual_expected_finish ?: $this->employeeExpectedFinish($task));

        if (! $clientExpected || ! $actual) {
            return null;
        }

        return $this->calendar->workingDaysBetween(
            CarbonImmutable::parse($clientExpected),
            CarbonImmutable::parse($actual)
        );
    }

    /**
     * Recompute and persist scheduling fields for a single task.
     */
    public function recompute(WorkflowTask $task): WorkflowTask
    {
        $task->client_expected_finish = $this->clientExpectedFinish($task);
        $task->actual_expected_finish = $this->employeeExpectedFinish($task);
        $task->delay_working_days     = $this->delayWorkingDays($task);
        $task->saveQuietly();

        return $task;
    }

    /**
     * Recompute the entire queue for an employee (re-runs the chain in order).
     *
     * Ordering rule, in priority:
     *   1. queue_order (admin drag-and-drop overrides everything else)
     *   2. assigned_date (legacy default before drag-and-drop)
     *   3. id (stable tiebreaker)
     *
     * Swaps in a user-specific WorkingHoursCalendar (firm holidays OR'd with
     * this engineer's leaves) for the duration of the recompute so P/Q skip
     * the engineer's leave days — without polluting the shared calendar
     * other callers may already be holding.
     */
    public function recomputeAssigneeQueue(int $userId): void
    {
        $previousCalendar = $this->calendar;
        $this->calendar = WorkingHoursCalendar::forUser($userId);

        try {
            // The engineer's queue is a MERGED list of their leaf tasks AND
            // subtasks — a phase that owns subtasks is unassigned (a container),
            // so its subtasks carry the real work and chain alongside any leaf
            // tasks. Settled rows stay in the ORDER (their R||Q advances the
            // chain) but are never rewritten — their schedule is history.
            $tasks = WorkflowTask::query()
                ->with(['tsr', 'workflow.project.client'])
                ->where('assigned_to', $userId)
                ->whereDoesntHave('subtasks')
                ->get()
                ->map(fn (WorkflowTask $t) => [
                    'm' => $t, 'sub' => false,
                    'qo' => $t->queue_order, 'date' => $t->assigned_date?->format('Y-m-d'), 'id' => $t->id,
                ]);

            $subs = Subtask::query()
                ->with(['parent.tsr', 'parent.workflow.project.client'])
                ->where('assigned_to', $userId)
                ->get()
                ->map(fn (Subtask $s) => [
                    'm' => $s, 'sub' => true,
                    'qo' => null, 'date' => $s->assigned_date?->format('Y-m-d'), 'id' => $s->id,
                ]);

            // Ordering mirrors the legacy task rule (queue_order NULLS LAST,
            // assigned_date, id); subtasks (no queue_order) fall in by date,
            // after a same-date task.
            $items = $tasks->concat($subs)->sort(function ($a, $b) {
                $qa = $a['qo'] ?? PHP_INT_MAX;
                $qb = $b['qo'] ?? PHP_INT_MAX;
                if ($qa !== $qb) return $qa <=> $qb;
                $da = $a['date'] ?? '9999-12-31';
                $db = $b['date'] ?? '9999-12-31';
                if ($da !== $db) return strcmp($da, $db);
                if ($a['sub'] !== $b['sub']) return $a['sub'] ? 1 : -1;
                return $a['id'] <=> $b['id'];
            })->values();

            $prevFinish = null;
            foreach ($items as $it) {
                $m = $it['m'];

                if (in_array($m->status, ['done', 'skipped'], true)) {
                    // A finished item anchors the next one at its ACTUAL finish:
                    // R (manual delivery) → completed_at (when it was closed) →
                    // Q (last estimate). So work chains off real completion times.
                    $prevFinish = $m->manual_override_finish ?: $m->completed_at ?: $m->actual_expected_finish ?: $prevFinish;
                    continue;
                }

                $hours = (float) ($m->expected_hours ?? 0);
                if ($it['sub']) {
                    $parent = $m->parent;
                    $isResp = ($parent?->tsr?->method) === 'Resp';
                    $actual = $this->factor->actualHoursRawForSubtask($m)
                            * (float) ($parent?->employee_hours_factor ?? 1);
                } else {
                    $isResp = ($m->tsr?->method) === 'Resp';
                    $actual = $this->factor->actualHoursRaw($m)
                            * (float) ($m->employee_hours_factor ?? 1);
                }

                $p = $this->computeClientExpected($m->assigned_date, $hours);
                $q = $this->computeEmployeeExpected($m->assigned_date, $prevFinish, $isResp, $actual);

                $m->client_expected_finish = $p;
                $m->actual_expected_finish = $q;
                $m->delay_working_days     = $this->computeDelayDays($p, $m->manual_override_finish, $q);
                $m->saveQuietly();

                $prevFinish = $m->manual_override_finish ?: $q ?: $prevFinish;
            }
        } finally {
            $this->calendar = $previousCalendar;
        }
    }

    // --- Chain primitives (shared by tasks + subtasks in the merged queue) ---

    /** P: assigned_date (snapped to start hour) + `$hours` working hours. */
    private function computeClientExpected($assignedDate, float $hours): ?CarbonImmutable
    {
        if (! $assignedDate || $hours <= 0) {
            return null;
        }
        $start = CarbonImmutable::parse($assignedDate)->setTime($this->calendar->startHour, 0);
        return $this->calendar->addWorkingHours($start, $hours);
    }

    /** Q: from $prevFinish (or evaluation_start), floored at assigned_date, + actual hours. */
    private function computeEmployeeExpected($assignedDate, $prevFinish, bool $isResp, float $actualHours): CarbonImmutable
    {
        $start = CarbonImmutable::parse($prevFinish ?: config('scheduling.evaluation_start'));

        if ($assignedDate) {
            $assignedStart = CarbonImmutable::parse($assignedDate)->setTime($this->calendar->startHour, 0);
            if ($assignedStart->greaterThan($start)) {
                $start = $assignedStart;
            }
        }

        if ($isResp) {
            return $this->calendar->snap($start);
        }

        $hours = round($actualHours, 2);
        return $hours <= 0 ? $this->calendar->snap($start) : $this->calendar->addWorkingHours($start, $hours);
    }

    /** S: working days between P and (R || Q). */
    private function computeDelayDays(?CarbonImmutable $p, $r, ?CarbonImmutable $q): ?int
    {
        $actual = $r ?: $q;
        if (! $p || ! $actual) {
            return null;
        }
        return $this->calendar->workingDaysBetween($p, CarbonImmutable::parse($actual));
    }

    /**
     * Find the task that immediately precedes `$task` in its assignee's queue.
     * Ordering matches {@see recomputeAssigneeQueue}: queue_order first, then
     * assigned_date, then id.
     */
    private function previousAssigneeTask(WorkflowTask $task): ?WorkflowTask
    {
        if (! $task->assigned_to) {
            return null;
        }

        // Build a (queue_order, assigned_date, id) sort key for the current
        // task — queue_order NULLs come *after* numbered ones, so we use a
        // large sentinel when the column is null.
        $nullSentinel = PHP_INT_MAX;
        $myOrder = $task->queue_order ?? $nullSentinel;
        $myDate  = $task->assigned_date?->format('Y-m-d') ?? '9999-12-31';
        $myId    = $task->id ?? PHP_INT_MAX;

        return WorkflowTask::query()
            ->where('assigned_to', $task->assigned_to)
            ->where('id', '!=', $task->id ?? 0)
            ->where(function ($q) use ($myOrder, $myDate, $myId, $nullSentinel) {
                // earlier queue_order
                $q->whereRaw('COALESCE(queue_order, ?) < ?', [$nullSentinel, $myOrder])
                  // same queue_order, earlier assigned_date
                  ->orWhere(function ($q) use ($myOrder, $myDate, $nullSentinel) {
                      $q->whereRaw('COALESCE(queue_order, ?) = ?', [$nullSentinel, $myOrder])
                        ->whereRaw('COALESCE(assigned_date, ?) < ?', ['9999-12-31', $myDate]);
                  })
                  // same queue_order + assigned_date, earlier id
                  ->orWhere(function ($q) use ($myOrder, $myDate, $myId, $nullSentinel) {
                      $q->whereRaw('COALESCE(queue_order, ?) = ?', [$nullSentinel, $myOrder])
                        ->whereRaw('COALESCE(assigned_date, ?) = ?', ['9999-12-31', $myDate])
                        ->where('id', '<', $myId);
                  });
            })
            ->orderByRaw('COALESCE(queue_order, ?) DESC', [$nullSentinel])
            ->orderByDesc('assigned_date')
            ->orderByDesc('id')
            ->first();
    }
}
