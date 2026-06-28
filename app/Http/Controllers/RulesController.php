<?php

namespace App\Http\Controllers;

use App\Models\FactorSetting;
use App\Models\Subtask;
use App\Models\WorkflowTask;
use App\Services\ActivityLogger;
use App\Services\FactorCalculator;
use App\Services\FactorRegistry;
use App\Services\TaskScheduler;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The "Rules" page — admin-only editor for the four-rule factor model
 * (R1 Case · R2 Area · R3 LOD · R4 Priority) plus the KPI parameters.
 *
 * config/factors.php holds the immutable defaults; admin edits are stored as a
 * JSON overlay in {@see FactorSetting} and merged at boot by {@see FactorRegistry}.
 * Saving recomputes K (expected_hours) for every task and reschedules every
 * active engineer queue so the change "affects all things" immediately.
 */
class RulesController extends Controller
{
    public function page(): View
    {
        $this->authorizeAdmin();

        // Already overlaid by AppServiceProvider::boot().
        $factors = config('factors');
        $setting = FactorSetting::current();

        return view('rules', [
            'factors'      => $factors,
            // Lookups → ordered [{key,value}] lists so Alpine can add/remove rows.
            'areaLookup'   => $this->lookupToList($factors['area']['lookup'] ?? []),
            'lodLookup'    => $this->lookupToList($factors['lod']['lookup'] ?? []),
            'lastEditedBy' => $setting->exists ? $setting->updatedBy?->name : null,
            'lastEditedAt' => $setting->exists ? $setting->updated_at?->toDayDateTimeString() : null,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $data = $request->validate([
            'case'           => ['required', 'array'],
            'case.Normal'    => ['required', 'numeric', 'min:0', 'max:10'],
            'case.edit'      => ['required', 'numeric', 'min:0', 'max:10'],
            'case.redesign'  => ['required', 'numeric', 'min:0', 'max:10'],

            'priority'           => ['required', 'array'],
            'priority.standard'  => ['required', 'numeric', 'min:0', 'max:10'],
            'priority.priority'  => ['required', 'numeric', 'min:0', 'max:10'],
            'priority.critical'  => ['required', 'numeric', 'min:0', 'max:10'],

            'area.baseline'       => ['required', 'integer', 'min:1'],
            'area.lookup'         => ['required', 'array', 'min:2'],
            'area.lookup.*.key'   => ['required', 'integer', 'min:0'],
            'area.lookup.*.value' => ['required', 'numeric', 'min:0', 'max:20'],

            'lod.baseline'       => ['required', 'integer', 'min:1'],
            'lod.lookup'         => ['required', 'array', 'min:2'],
            'lod.lookup.*.key'   => ['required', 'integer', 'min:0'],
            'lod.lookup.*.value' => ['required', 'numeric', 'min:0', 'max:20'],

            // scale & area_span are divisors in FactorCalculator — never 0.
            'kpi.scale'          => ['required', 'numeric', 'min:0.0001'],
            'kpi.fallback_hours' => ['required', 'numeric', 'min:0'],
            'kpi.area_baseline'  => ['required', 'numeric'],
            'kpi.area_span'      => ['required', 'numeric', 'not_in:0'],
        ]);

        $payload = [
            'case' => [
                'Normal'   => (float) $data['case']['Normal'],
                'edit'     => (float) $data['case']['edit'],
                'redesign' => (float) $data['case']['redesign'],
            ],
            'priority' => [
                'standard' => (float) $data['priority']['standard'],
                'priority' => (float) $data['priority']['priority'],
                'critical' => (float) $data['priority']['critical'],
            ],
            'area' => [
                'baseline' => (int) $data['area']['baseline'],
                'lookup'   => $this->listToLookup($data['area']['lookup']),
            ],
            'lod' => [
                'baseline' => (int) $data['lod']['baseline'],
                'lookup'   => $this->listToLookup($data['lod']['lookup']),
            ],
            'kpi' => [
                'scale'          => (float) $data['kpi']['scale'],
                'fallback_hours' => (float) $data['kpi']['fallback_hours'],
                'area_baseline'  => (float) $data['kpi']['area_baseline'],
                'area_span'      => (float) $data['kpi']['area_span'],
            ],
        ];

        DB::transaction(function () use ($payload) {
            $setting = FactorSetting::current();
            $before  = $setting->payload ?? FactorRegistry::defaults();
            $setting->payload = $payload;
            $setting->updated_by_user_id = Auth::id();
            $setting->save(); // fires saved → cache forget

            // The boot overlay ran with the OLD values; re-apply in-process so
            // the recompute below uses the just-saved factors. Cache::forget
            // (fired by the model's saved event) alone isn't enough — runtime
            // config was already overwritten at boot.
            config(['factors' => FactorRegistry::resolved()]);

            $this->recomputeEverything();

            ActivityLogger::log(
                'rules.updated',
                $setting,
                ['payload' => ['old' => $before, 'new' => $payload]],
                'Factor rules',
            );
        });

        return response()->json(['ok' => true]);
    }

    /**
     * A factor change can move any of K's inputs (case/priority) and the
     * schedule chain's inputs (lod/area), so always run BOTH passes:
     *   1. Recompute K (expected_hours) for every task with a TSR base.
     *   2. Reschedule P/Q/S for every active engineer queue.
     * KPI / Actual h are derived live — no stored value to touch.
     */
    private function recomputeEverything(): void
    {
        $factor = app(FactorCalculator::class);

        WorkflowTask::query()
            ->with('tsr', 'workflow.project')
            ->whereHas('tsr')
            // Don't rewrite billed K on settled tasks — already invoiced history.
            ->whereNotIn('status', ['done', 'skipped'])
            ->cursor()
            ->each(function (WorkflowTask $task) use ($factor) {
                $base = (float) (optional($task->tsr)->expect_hours ?? 0);
                if ($base > 0) {
                    // expected_hours change cascades subtask rebalance + the
                    // scheduler via the WorkflowTask saved hooks.
                    $task->expected_hours = $factor->clientHours($base, $task);
                    $task->save();
                }
            });

        $scheduler = TaskScheduler::fromConfig();

        // Container phases carry assigned_to=NULL — their subtasks hold the
        // assignment. Union both tables so subtask-only engineers are rebuilt too.
        $taskAssignees = WorkflowTask::query()
            ->whereNotNull('assigned_to')
            ->whereIn('status', ['locked', 'open', 'in_progress'])
            ->distinct()
            ->pluck('assigned_to');

        $subtaskAssignees = Subtask::query()
            ->whereNotNull('assigned_to')
            ->whereIn('status', ['open', 'in_progress'])
            ->distinct()
            ->pluck('assigned_to');

        $taskAssignees
            ->merge($subtaskAssignees)
            ->unique()
            ->each(fn ($uid) => $scheduler->recomputeAssigneeQueue((int) $uid));
    }

    /**
     * [400 => 1.0, 600 => 1.31] → [['key' => 400, 'value' => 1.0], ...],
     * sorted by key for a stable UI.
     *
     * @param  array<int|string, mixed>  $lookup
     * @return array<int, array{key: int, value: float}>
     */
    private function lookupToList(array $lookup): array
    {
        $list = [];
        foreach ($lookup as $key => $value) {
            $list[] = ['key' => (int) $key, 'value' => (float) $value];
        }
        usort($list, fn ($a, $b) => $a['key'] <=> $b['key']);

        return $list;
    }

    /**
     * [['key' => 400, 'value' => 1.0], ...] → [400 => 1.0, ...].
     * Dedupes keys (last wins) and sorts ascending so interpolate() walks a
     * clean curve.
     *
     * @param  array<int, array{key: mixed, value: mixed}>  $list
     * @return array<int, float>
     */
    private function listToLookup(array $list): array
    {
        $map = [];
        foreach ($list as $row) {
            $map[(int) $row['key']] = (float) $row['value'];
        }
        ksort($map);

        return $map;
    }

    private function authorizeAdmin(): void
    {
        if (! Auth::user()?->hasRole('admin')) {
            abort(403, 'Only admins can manage rules.');
        }
    }
}
