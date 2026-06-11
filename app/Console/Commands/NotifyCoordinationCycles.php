<?php

namespace App\Console\Commands;

use App\Models\Subtask;
use App\Models\User;
use App\Models\WorkflowTask;
use App\Notifications\CoordinationCycleDueNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Daily sweep: find tasks (or subtasks) the ENGINEER has finished
 * (employee_status='done') but that admin/PM haven't signed off yet, and — once
 * a full coordination cycle has passed since the engineer finished — ping the
 * managers to act (approve, or tick "sent" then approve, or edit/redesign).
 *
 * The cycle ANCHOR is `employee_done_at` (when the engineer marked done), NOT
 * when the task opened — nothing needs chasing while the engineer is still
 * working. The DURATION is `tsrs.notification_cycle` (days). Each send re-anchors
 * `coordination_notified_at`, so the reminder RECURS every cycle until the unit
 * is approved / edited / redesigned (any of which removes it from the ready-to-
 * close set or re-anchors it). Mirrors the one-shot `holds:notify-expired`
 * command, but recurring rather than once-per-window.
 *
 * Requires the system cron to run `php artisan schedule:run` every minute
 * (see routes/console.php).
 */
class NotifyCoordinationCycles extends Command
{
    protected $signature = 'coordination:notify-cycles';

    protected $description = 'Remind admins/PMs about open tasks whose coordination cycle has elapsed';

    public function handle(): int
    {
        $now = now();
        $due = collect();

        // A unit is due when (last reminder || engineer-done time) + cycle days
        // <= now. The first reminder fires one full cycle after the engineer
        // marked done; subsequent ones every cycle off coordination_notified_at.
        $isDue = function ($unit, int $cycle) use ($now): bool {
            $anchor = $unit->coordination_notified_at ?? $unit->employee_done_at;
            return $anchor !== null && $anchor->copy()->addDays($cycle)->lte($now);
        };

        // 1) Ready-to-close SUBTASKS — engineer finished, awaiting sign-off.
        //    Cycle = subtask TSR's cycle, falling back to the parent phase's.
        Subtask::query()
            ->where('employee_status', 'done')
            ->whereIn('status', ['open', 'in_progress'])
            ->whereNotNull('employee_done_at')
            ->with([
                'tsr:id,name,notification_cycle',
                'parent.tsr:id,name,notification_cycle',
                'parent.workflow.project.client',
            ])
            ->cursor()
            ->each(function (Subtask $sub) use ($isDue, $due) {
                $project = $sub->parent?->workflow?->project;
                if (! $project || $project->status === 'hold') {
                    return;
                }
                $cycle = $sub->tsr?->notification_cycle ?? $sub->parent?->tsr?->notification_cycle;
                if (! $cycle || ! $isDue($sub, (int) $cycle)) {
                    return;
                }
                $due->push(['unit' => $sub, 'is_subtask' => true, 'project' => $project, 'cycle' => (int) $cycle]);
            });

        // 2) Ready-to-close TASKS with NO subtasks (a phase WITH subtasks is
        //    represented by its subtask above — skip here to avoid double-ping).
        WorkflowTask::query()
            ->where('employee_status', 'done')
            ->whereIn('status', ['open', 'in_progress'])
            ->whereNotNull('employee_done_at')
            ->whereDoesntHave('subtasks')
            ->with([
                'tsr:id,name,notification_cycle',
                'workflow.project.client',
            ])
            ->cursor()
            ->each(function (WorkflowTask $task) use ($isDue, $due) {
                $project = $task->workflow?->project;
                if (! $project || $project->status === 'hold') {
                    return;
                }
                $cycle = $task->tsr?->notification_cycle;
                if (! $cycle || ! $isDue($task, (int) $cycle)) {
                    return;
                }
                $due->push(['unit' => $task, 'is_subtask' => false, 'project' => $project, 'cycle' => (int) $cycle]);
            });

        if ($due->isEmpty()) {
            $this->info('No coordination cycles due.');
            return self::SUCCESS;
        }

        $recipients = User::query()
            ->where(function ($q) {
                $q->whereIn('role', ['admin', 'pm'])
                  ->orWhereHas('secondaryRoles', fn ($r) => $r->whereIn('role', ['admin', 'pm']));
            })
            ->get();

        if ($recipients->isEmpty()) {
            $this->warn('Coordination cycles due but no admin/PM to notify.');
            return self::SUCCESS;
        }

        foreach ($due as $item) {
            Notification::send($recipients, new CoordinationCycleDueNotification(
                $item['unit'],
                $item['is_subtask'],
                $item['project'],
                $item['cycle'],
            ));
            // Quiet stamp: re-anchor the cycle so the next reminder is `cycle`
            // days out. saveQuietly so no scheduler/notification hook fires.
            $item['unit']->coordination_notified_at = $now;
            $item['unit']->saveQuietly();
        }

        $this->info("Reminded {$recipients->count()} manager(s) about {$due->count()} ready-to-close task(s).");

        return self::SUCCESS;
    }
}
