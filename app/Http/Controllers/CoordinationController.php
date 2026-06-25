<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\WorkflowTask;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Coordination board (admin/PM only). One row per active project showing the
 * task that's open right now plus the next task in line — so whoever runs
 * delivery can chase the open work, tick "sent to client/third party", and
 * approve / edit / redesign without hopping between project pages.
 *
 * The "open unit" is the actual unit of work: for a plain phase that's the
 * task; for a phase broken into subtasks it's the open subtask (the phase is
 * just a container). Actions and the inline assignee picker reuse the existing
 * /tasks/* and /subtasks/* endpoints — this page adds no new mutation route
 * beyond the manual `coordination_sent` flag (PATCHed via those same updates).
 *
 * The recurring reminder itself is driven off tsrs.notification_cycle by the
 * `coordination:notify-cycles` command; this page only visualises it.
 */
class CoordinationController extends Controller
{
    public function index(Request $request): View
    {
        if (! $request->user()?->hasRole('admin', 'pm')) {
            abort(403, 'Coordination is visible to admin/PM only.');
        }

        // Active projects only. `hold` is excluded — its tasks are frozen and
        // can't be started/completed/reworked, so there's nothing to action.
        $projects = Project::query()
            ->whereIn('status', ['in_progress', 'waiting'])
            ->with([
                'client:id,name',
                'workflow.tasks' => fn ($q) => $q->orderBy('order')->orderBy('id'),
                'workflow.tasks.tsr:id,name,method,notification_cycle',
                'workflow.tasks.assignee:id,name',
                'workflow.tasks.subtasks' => fn ($q) => $q->orderBy('order')->orderBy('id'),
                'workflow.tasks.subtasks.tsr:id,name,notification_cycle',
                'workflow.tasks.subtasks.assignee:id,name',
            ])
            ->orderBy('name')
            ->get();

        $rows = collect();

        foreach ($projects as $project) {
            $tasks = $project->workflow?->tasks ?? collect();
            if ($tasks->isEmpty()) {
                continue;
            }

            // The currently-open phase: first task open/in_progress in workflow
            // order. Nothing open → nothing to coordinate, skip the project.
            $openTask = $tasks->first(fn ($t) => in_array($t->status, ['open', 'in_progress'], true));
            if (! $openTask) {
                continue;
            }

            // Resolve the unit(s) of work for the open phase. A phase with
            // subtasks delegates the work (and the assignment) to its subtasks,
            // and they run in PARALLEL — so surface EVERY active subtask (each
            // independently assignable / approvable), not just the first. That's
            // what lets admin/PM assign all of a phase's subtasks from the board.
            // If every subtask is already settled but the phase is still open
            // (e.g. auto-close was blocked), fall back to the phase itself so
            // admin/PM can still approve it — but it isn't directly assignable.
            // A `skipped` subtask is excluded (it's disabled for this project).
            $units = collect();
            if ($openTask->subtasks->isNotEmpty()) {
                $activeSubs = $openTask->subtasks->filter(
                    fn ($s) => in_array($s->status, ['open', 'in_progress'], true)
                );
                if ($activeSubs->isNotEmpty()) {
                    foreach ($activeSubs as $sub) {
                        $units->push(['unit' => $sub, 'is_subtask' => true, 'assignable' => true]);
                    }
                } else {
                    $units->push(['unit' => $openTask, 'is_subtask' => false, 'assignable' => false]);
                }
            } else {
                $units->push(['unit' => $openTask, 'is_subtask' => false, 'assignable' => true]);
            }

            // Next task in line = the first NON-disabled row after the open
            // phase in order. Skipping over `skipped` rows means a disabled task
            // never shows up as the upcoming work to pre-assign.
            $openIndex = $tasks->search(fn ($t) => $t->id === $openTask->id);
            $nextTask  = $openIndex !== false
                ? $tasks->slice($openIndex + 1)->first(fn ($t) => $t->status !== 'skipped')
                : null;

            // Assignable units for the NEXT task — so admin/PM can PRE-ASSIGN the
            // upcoming work right here (even while it's still locked; subtasks are
            // materialised at task-creation so they already exist). A phase that
            // owns subtasks is never assigned directly — we surface its subtasks
            // (the children we actually assign) instead of the phase.
            $nextUnits = collect();
            if ($nextTask) {
                if ($nextTask->subtasks->isNotEmpty()) {
                    foreach ($nextTask->subtasks as $s) {
                        $nextUnits->push([
                            'unit_id'       => $s->id,
                            'is_subtask'    => true,
                            'name'          => $s->tsr?->name ?? $s->name,
                            'tsr_id'        => $s->tsr_id !== null ? (string) $s->tsr_id : '',
                            'assigned_to'   => $s->assigned_to !== null ? (string) $s->assigned_to : '',
                            'assignee_name' => $s->assignee?->name,
                        ]);
                    }
                } else {
                    $nextUnits->push([
                        'unit_id'       => $nextTask->id,
                        'is_subtask'    => false,
                        'name'          => $nextTask->tsr?->name ?? $nextTask->name,
                        'tsr_id'        => $nextTask->tsr_id !== null ? (string) $nextTask->tsr_id : '',
                        'assigned_to'   => $nextTask->assigned_to !== null ? (string) $nextTask->assigned_to : '',
                        'assignee_name' => $nextTask->assignee?->name,
                    ]);
                }
            }

            // One board row PER active unit of the open phase (every parallel
            // subtask, or the single leaf/container). Each is judged on its own
            // state so all of a phase's subtasks can be assigned at once.
            foreach ($units as $u) {
                $unit       = $u['unit'];
                $isSubtask  = $u['is_subtask'];
                $assignable = $u['assignable'];

                // Effective reminder cadence. On a subtask the subtask TSR's cycle
                // wins, falling back to the parent phase TSR's cycle. Null anywhere
                // → no reminder (the ring renders muted).
                $cycle = $isSubtask
                    ? ($unit->tsr?->notification_cycle ?? $openTask->tsr?->notification_cycle)
                    : $unit->tsr?->notification_cycle;

                // The board surfaces work that needs a MANAGER action:
                //  - DECISION: a unit the engineer marked done (or a container phase
                //    whose subtasks are all settled) — awaiting approve/edit/redesign.
                //  - ASSIGNMENT: an active leaf/subtask with no owner. Plain
                //    in-progress, already-owned work is hidden.
                $ready           = $unit->employee_status === 'done' || ! $assignable;
                $needsAssignment = $assignable && $unit->assigned_to === null && $unit->employee_status !== 'done';
                if (! $ready && ! $needsAssignment) {
                    continue;
                }

                $rows->push([
                    'project_id'               => $project->id,
                    'project'                  => $project->name,
                    'client'                   => $project->client?->name,
                    'unit_id'                  => $unit->id,
                    'is_subtask'               => $isSubtask,
                    'assignable'               => $assignable,
                    'task'                     => $unit->tsr?->name ?? $unit->name,
                    'status'                   => $unit->status,
                    'assigned_to'              => $unit->assigned_to !== null ? (string) $unit->assigned_to : '',
                    'assignee_name'            => $unit->assignee?->name,
                    'tsr_id'                   => $unit->tsr_id !== null ? (string) $unit->tsr_id : '',
                    'coordination_sent'        => (bool) $unit->coordination_sent,
                    'completed_at'             => optional($unit->completed_at)->format('Y-m-d'),
                    'client_expected_finish'   => optional($unit->client_expected_finish)->format('Y-m-d H:i'),
                    'next_task'                => $nextTask ? ($nextTask->tsr?->name ?? $nextTask->name) : null,
                    'next_status'              => $nextTask?->status,
                    'next_units'               => $nextUnits->all(),
                    'notification_cycle'       => $cycle,
                    'opened_at'                => optional($unit->opened_at)->toIso8601String(),
                    'coordination_notified_at' => optional($unit->coordination_notified_at)->toIso8601String(),
                    // Engineer-side progress. The reminder cycle only runs once the
                    // engineer has marked done (ready=true), anchored on employee_done_at.
                    // A container phase whose subtasks are all settled but is still
                    // open (!assignable) is likewise awaiting the manager — count it
                    // ready so it floats up and doesn't show a misleading "working" badge.
                    'employee_status'          => $unit->employee_status,
                    'employee_done_at'         => optional($unit->employee_done_at)->toIso8601String(),
                    'ready'                    => $ready,
                    'needs_assignment'         => $needsAssignment,
                ]);
            }
        }

        // Ready-to-close units (engineer finished, awaiting a manager decision)
        // float to the top — those are the ones the board exists to chase.
        // sortByDesc is stable, so project-name order holds within each group.
        $rows = $rows->sortByDesc('ready')->values();

        // Pool + eligibility for the inline assignee picker — same shape the
        // /tsr-page and project-detail pickers consume (id, display role, and
        // a lowercased role list the JS filters the executor pool by).
        $eligibleRoles = ['engineer', 'freelancer', 'accountant'];
        $employees = User::with('secondaryRoles')
            ->where(function ($q) use ($eligibleRoles) {
                $q->whereIn('role', $eligibleRoles)
                  ->orWhereHas('secondaryRoles', fn ($q) => $q->whereIn('role', $eligibleRoles));
            })
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn ($u) => [
                'id'    => (int) $u->id,
                'name'  => $u->name,
                'role'  => implode(' · ', $u->roleList()),
                'roles' => array_map('strtolower', $u->roleList()),
            ])
            ->values();

        $tsrs = Tsr::orderBy('name')->get(['id', 'name', 'method'])
            ->map(fn ($t) => ['id' => (int) $t->id, 'name' => $t->name, 'method' => $t->method])
            ->values();

        // tsr_id (string) → eligible user_ids (strings). Empty = open to all.
        $tsrEligibility = Tsr::with('eligibleUsers:id')->get(['id'])->mapWithKeys(fn ($t) => [
            (string) $t->id => $t->eligibleUsers->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
        ]);

        // Per-(TSR, employee) average DELAY — the "how late is this person, on
        // THIS task type specifically" signal that drives the next-task picker
        // (someone can be sharp on one TSR yet chronically late on another).
        // Averages stored delay_working_days (column S, working days past the
        // client-promised P) across every DONE task + subtask of that TSR. Both
        // tables share the same tsr_id, so we sum/count across both then average.
        $delayAgg = []; // "tsrId|userId" => ['sum' => float, 'count' => int]
        $accumulate = function ($rows) use (&$delayAgg) {
            foreach ($rows as $r) {
                $key = $r->tsr_id . '|' . $r->assigned_to;
                $delayAgg[$key]['sum']   = ($delayAgg[$key]['sum'] ?? 0) + (float) $r->total_delay;
                $delayAgg[$key]['count'] = ($delayAgg[$key]['count'] ?? 0) + (int) $r->cnt;
            }
        };
        // NB: a tsr_id is either main-kind or subtask-kind in the catalog, never
        // both, so pooling WorkflowTask + Subtask rows by raw tsr_id never blends
        // two different task types. reworked_from_id rows (re-do work) are
        // excluded so a long edit/redesign doesn't inflate an engineer's average
        // for an upcoming clean run — we rank on first-pass performance.
        $delayQuery = fn ($model) => $model::query()
            ->where('status', 'done')
            ->whereNull('reworked_from_id')
            ->whereNotNull('assigned_to')
            ->whereNotNull('tsr_id')
            ->whereNotNull('delay_working_days')
            ->selectRaw('tsr_id, assigned_to, SUM(delay_working_days) as total_delay, COUNT(*) as cnt')
            ->groupBy('tsr_id', 'assigned_to')
            ->get();
        $accumulate($delayQuery(WorkflowTask::class));
        $accumulate($delayQuery(Subtask::class));

        $delayStats = []; // [tsrId][userId] => ['avg' => float|null, 'count' => int]
        foreach ($delayAgg as $key => $v) {
            [$tsrId, $userId] = explode('|', $key);
            $delayStats[(string) $tsrId][(string) $userId] = [
                'avg'   => $v['count'] ? round($v['sum'] / $v['count'], 1) : null,
                'count' => $v['count'],
            ];
        }

        return view('coordination', [
            'rows'           => $rows->values(),
            'employees'      => $employees,
            'delayStats'     => $delayStats,
            'tsrs'           => $tsrs,
            'tsrEligibility' => $tsrEligibility,
        ]);
    }
}
