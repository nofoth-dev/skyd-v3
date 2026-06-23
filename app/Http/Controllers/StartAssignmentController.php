<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\WorkflowTask;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Powers the "assign the first task" step that fires the moment a project gets a
 * start_date (the trigger that auto-starts its workflow). With project-detail
 * read-only and Coordination scoped to engineer-DONE work, this is the one
 * surface for assigning a freshly-started project's entry work.
 *
 * Returns the project's currently-active, UNASSIGNED units — leaf tasks, or the
 * open subtasks of a phase (we never assign a phase that owns subtasks) — each
 * with its eligible employees ranked by how late they historically run on THAT
 * exact TSR (least delay first), the same signal the Coordination next-task
 * picker uses.
 */
class StartAssignmentController extends Controller
{
    public function units(Project $project): JsonResponse
    {
        if (! Auth::user()?->hasRole('admin', 'pm')) {
            throw new AuthorizationException('Only admin or PM can assign work.');
        }

        $project->loadMissing([
            'workflow.tasks' => fn ($q) => $q->orderBy('order')->orderBy('id'),
            'workflow.tasks.tsr:id,name,method',
            'workflow.tasks.subtasks' => fn ($q) => $q->orderBy('order')->orderBy('id'),
            'workflow.tasks.subtasks.tsr:id,name',
        ]);

        $delay     = $this->delayByTsrUser();
        $employees = $this->employeePool();
        $eligibility = $this->tsrEligibility();

        $active = ['open', 'in_progress'];
        $units  = collect();

        foreach ($project->workflow?->tasks ?? collect() as $task) {
            if (! in_array($task->status, $active, true)) {
                continue;
            }
            if ($task->subtasks->isNotEmpty()) {
                // Phase: assign its open, unassigned subtasks (never the phase).
                foreach ($task->subtasks as $s) {
                    if (in_array($s->status, $active, true) && $s->assigned_to === null) {
                        $units->push($this->unitPayload($s->id, true, $s->tsr?->name ?? $s->name, $s->tsr_id, $delay, $employees, $eligibility));
                    }
                }
            } elseif ($task->assigned_to === null) {
                $units->push($this->unitPayload($task->id, false, $task->tsr?->name ?? $task->name, $task->tsr_id, $delay, $employees, $eligibility));
            }
        }

        return response()->json([
            'project_id'       => $project->id,
            'project'          => $project->name,
            'needs_assignment' => $units->isNotEmpty(),
            'units'            => $units->values()->all(),
        ]);
    }

    private function unitPayload(int $unitId, bool $isSubtask, string $name, ?int $tsrId, array $delay, $employees, array $eligibility): array
    {
        return [
            'unit_id'    => $unitId,
            'is_subtask' => $isSubtask,
            'name'       => $name,
            'tsr_id'     => $tsrId !== null ? (string) $tsrId : '',
            'ranked'     => $this->rankedEligible($tsrId, $delay, $employees, $eligibility),
        ];
    }

    /** Eligible employees for a TSR, decorated with avg delay + sorted best-first. */
    private function rankedEligible(?int $tsrId, array $delay, $employees, array $eligibility): array
    {
        $key     = $tsrId !== null ? (string) $tsrId : '';
        $allowed = $eligibility[$key] ?? [];
        $pool    = $employees->filter(function ($u) use ($allowed) {
            if (! empty($allowed)) {
                return in_array((string) $u['id'], $allowed, true);
            }
            return ! empty(array_intersect($u['roles'], ['engineer', 'freelancer']));
        });

        $tsrDelay = $delay[$key] ?? [];
        $ranked = $pool->map(function ($u) use ($tsrDelay) {
            $s = $tsrDelay[(string) $u['id']] ?? null;
            return [
                'id'         => $u['id'],
                'name'       => $u['name'],
                'avg_delay'  => $s['avg'] ?? null,
                'count'      => $s['count'] ?? 0,
            ];
        })->sort(function ($a, $b) {
            $ra = $a['avg_delay'] !== null && $a['count'] >= 2;
            $rb = $b['avg_delay'] !== null && $b['count'] >= 2;
            if ($ra !== $rb) {
                return $ra ? -1 : 1;
            }
            $ha = $a['avg_delay'] !== null;
            $hb = $b['avg_delay'] !== null;
            if ($ha !== $hb) {
                return $ha ? -1 : 1;
            }
            if ($a['avg_delay'] === null) {
                return 0;
            }
            return $a['avg_delay'] <=> $b['avg_delay'];
        });

        return $ranked->values()->all();
    }

    /** [tsrId => [userId => ['avg'=>, 'count'=>]]] — same metric as Coordination. */
    private function delayByTsrUser(): array
    {
        $agg = [];
        $accumulate = function ($rows) use (&$agg) {
            foreach ($rows as $r) {
                $key = $r->tsr_id . '|' . $r->assigned_to;
                $agg[$key]['sum']   = ($agg[$key]['sum'] ?? 0) + (float) $r->total_delay;
                $agg[$key]['count'] = ($agg[$key]['count'] ?? 0) + (int) $r->cnt;
            }
        };
        $query = fn ($model) => $model::query()
            ->where('status', 'done')
            ->whereNull('reworked_from_id')
            ->whereNotNull('assigned_to')
            ->whereNotNull('tsr_id')
            ->whereNotNull('delay_working_days')
            ->selectRaw('tsr_id, assigned_to, SUM(delay_working_days) as total_delay, COUNT(*) as cnt')
            ->groupBy('tsr_id', 'assigned_to')
            ->get();
        $accumulate($query(WorkflowTask::class));
        $accumulate($query(Subtask::class));

        $out = [];
        foreach ($agg as $key => $v) {
            [$tsrId, $userId] = explode('|', $key);
            $out[(string) $tsrId][(string) $userId] = [
                'avg'   => $v['count'] ? round($v['sum'] / $v['count'], 1) : null,
                'count' => $v['count'],
            ];
        }

        return $out;
    }

    private function employeePool()
    {
        $roles = ['engineer', 'freelancer', 'accountant'];

        return User::with('secondaryRoles')
            ->where(function ($q) use ($roles) {
                $q->whereIn('role', $roles)
                  ->orWhereHas('secondaryRoles', fn ($q) => $q->whereIn('role', $roles));
            })
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn ($u) => [
                'id'    => (int) $u->id,
                'name'  => $u->name,
                'roles' => array_map('strtolower', $u->roleList()),
            ]);
    }

    /** tsr_id (string) => eligible user_ids (strings). Empty = open to all. */
    private function tsrEligibility(): array
    {
        return Tsr::with('eligibleUsers:id')->get(['id'])->mapWithKeys(fn ($t) => [
            (string) $t->id => $t->eligibleUsers->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
        ])->all();
    }
}
