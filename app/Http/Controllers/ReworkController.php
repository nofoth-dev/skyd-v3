<?php

namespace App\Http\Controllers;

use App\Models\TaskCaseRequest;
use App\Services\FactorCalculator;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Admin/PM audit of every task that was edited or redesigned.
 *
 * Approving an edit/redesign case-change request spawns a separate "rework"
 * task ({@see TaskCaseRequest::approve}); this page lists those approvals with
 * the full lineage — original task, scope change, reason, who requested, who
 * approved, and the rework's own client-hours (K) and KPI.
 */
class ReworkController extends Controller
{
    public function __construct(private FactorCalculator $factor) {}

    public function index(Request $request): View
    {
        if (! $request->user()?->hasRole('admin', 'pm')) {
            abort(403, 'Reworks are visible to admin/PM only.');
        }

        $rows = TaskCaseRequest::query()
            ->where('status', 'approved')
            ->where(fn ($q) => $q->whereNotNull('created_task_id')->orWhereNotNull('created_subtask_id'))
            ->with([
                'task.workflow.project.client',
                'task.tsr',
                'subtask',
                'createdTask.tsr',
                'createdTask.assignee:id,name',
                'createdTask.workflow.project',
                'createdSubtask.assignee:id,name',
                'requester:id,name',
                'reviewer:id,name',
            ])
            ->latest('reviewed_at')
            ->get()
            ->map(function (TaskCaseRequest $r) {
                $isSubtask = $r->created_subtask_id !== null;
                $rework    = $isSubtask ? $r->createdSubtask : $r->createdTask;
                $project   = $r->task?->workflow?->project ?? $r->createdTask?->workflow?->project;

                return [
                    'id'          => $r->id,
                    'project'     => $project?->name,
                    'project_id'  => $project?->id,
                    'client'      => $project?->client?->name,
                    'original'    => $isSubtask
                                        ? ($r->subtask?->name ?? $r->task?->name)
                                        : ($r->task?->tsr?->name ?? $r->task?->name),
                    'rework'      => $rework?->name,
                    'is_subtask'  => $isSubtask,
                    'from_case'   => $r->from_case,
                    'to_case'     => $r->to_case,
                    'reason'      => $r->reason,
                    'review_note' => $r->review_note,
                    'requester'   => $r->requester?->name,
                    'reviewer'    => $r->reviewer?->name,
                    'assignee'    => $rework?->assignee?->name,
                    'reviewed_at' => optional($r->reviewed_at)->format('Y-m-d H:i'),
                    'rework_k'    => $rework?->expected_hours !== null ? (float) $rework->expected_hours : null,
                    // KPI lives on main tasks only; subtask reworks have none.
                    'rework_kpi'  => (! $isSubtask && $rework) ? $this->factor->kpiPoint($rework) : null,
                ];
            });

        return view('reworks', [
            'rows'          => $rows,
            'editCount'     => $rows->where('to_case', 'edit')->count(),
            'redesignCount' => $rows->where('to_case', 'redesign')->count(),
        ]);
    }
}
