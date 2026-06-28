<?php

namespace App\Services;

use App\Models\Subtask;
use App\Models\WorkflowTask;

class FactorCalculator
{
    public function caseFactor(string $case): float
    {
        return (float) (config("factors.case.$case") ?? 1.0);
    }

    public function priorityFactor(string $priority): float
    {
        return (float) (config("factors.priority.$priority") ?? 1.0);
    }

    public function lodFactor(int|string $lod): float
    {
        return $this->lookup((string) $lod, config('factors.lod.lookup'), 1.0);
    }

    public function areaFactor(int $area): float
    {
        $lookup = config('factors.area.lookup');

        if (isset($lookup[$area])) {
            return (float) $lookup[$area];
        }

        return $this->interpolate($area, $lookup);
    }

    /**
     * What changes the *client-promised* hours (column K · Client h).
     * Case decides the scope of work, priority compresses the promised window.
     * LOD/area do NOT belong here — they describe how much actual work
     * the engineer does, not what the client has been quoted.
     */
    public function clientFactor(WorkflowTask $task): float
    {
        $project = $task->workflow?->project;

        return $this->caseFactor($task->case ?? 'Normal')
             * $this->priorityFactor($project?->priority ?? 'standard');
    }

    /**
     * Extra multiplier applied on top of client hours to get the *actual*
     * effort the assignee will spend (column Q chain).
     *
     * Operational / responsibility work (TSR method `ops` or `Resp`) is fixed —
     * it does NOT scale with the project's design complexity, so LOD and area
     * don't apply and this returns 1.0 for those tasks.
     */
    public function complexityMultiplier(WorkflowTask $task): float
    {
        $method = strtolower((string) ($task->tsr?->method ?? ''));
        if (in_array($method, ['ops', 'resp'], true)) {
            return 1.0;
        }

        $project = $task->workflow?->project;

        return $this->lodFactor($project?->lod ?? config('factors.lod.baseline'))
             * $this->areaFactor($project?->area ?? config('factors.area.baseline'));
    }

    /**
     * Client h (column K) — what the CLIENT is billed: TSR base × priority ONLY.
     * The case factor (edit/redesign) deliberately does NOT reduce billed hours
     * — a redo is billed the same; case only scales the engineer's Actual h and
     * KPI. See {@see actualHoursRaw} / {@see kpiPoint}.
     */
    public function clientHours(float $baseHours, WorkflowTask $task): float
    {
        $project = $task->workflow?->project;
        return round($baseHours * $this->priorityFactor($project?->priority ?? 'standard'), 2);
    }

    /**
     * The real-effort base for a task — the firm's estimate of the hours the
     * work *actually* takes, independent of what the client is billed.
     *
     * Source is the TSR's `actual_hours` column (the "Actual h" the firm types
     * on /tsr-page). Returns null when it isn't set, so callers fall back to
     * the client-promised hours (historical behaviour: actual == client base).
     *
     * Example: a "Won design phase" TSR can be billed `expect_hours = 240`
     * (Client h) yet really take `actual_hours = 8`; this returns 8.
     */
    public function actualBaseHours(WorkflowTask $task): ?float
    {
        $real = (float) ($task->tsr?->actual_hours ?? 0);
        return $real > 0 ? $real : null;
    }

    /**
     * Actual effort hours — column "Actual h" / the Q-chain length — EXCLUDING
     * the per-engineer factor, which {@see TaskScheduler} applies separately.
     *
     *   - TSR has actual_hours → actual_hours × (case × priority) × (LOD × area)
     *   - otherwise (fallback) → K × case × (LOD × area)
     *
     * Both paths carry the case factor (edit/redesign) — that's the whole point
     * of Actual h: it reflects the reduced effort of a redo even though Client h
     * (K) no longer does. K already folds in priority, so the fallback layers
     * case + LOD + area on top of it.
     */
    public function actualHours(WorkflowTask $task): float
    {
        return round($this->actualHoursRaw($task), 2);
    }

    /**
     * Same as {@see actualHours} but WITHOUT the final 2-dp round, so callers
     * that layer the per-engineer factor on top (TaskScheduler) can round ONCE
     * over the whole product — matching the sheet / project-detail JS, which
     * computes round(base × employee_factor). Pre-rounding here and then
     * multiplying by the factor drifted the displayed Actual h from the hours
     * actually fed into the Q chain whenever employee_hours_factor ≠ 1.
     */
    public function actualHoursRaw(WorkflowTask $task): float
    {
        $real = $this->actualBaseHours($task);
        if ($real !== null) {
            return $real * $this->clientFactor($task) * $this->complexityMultiplier($task);
        }
        // Fallback: K holds base × priority (no case), so re-apply the case
        // factor here to keep Actual h responsive to edit/redesign.
        return (float) ($task->expected_hours ?? 0)
             * $this->caseFactor($task->case ?? 'Normal')
             * $this->complexityMultiplier($task);
    }

    /**
     * Actual-effort hours for a SUBTASK (no per-engineer factor), mirroring
     * {@see actualHoursRaw} but sourced from the parent phase:
     *   - parent has TSR actual_hours → (its sliced share) × case × priority × complexity
     *     (K-proportional when parent K > 0, else an equal 1/n split of the
     *     parent actual base — so a phase billed K = 0 still spreads its real
     *     effort across subtasks instead of collapsing to 0)
     *   - otherwise (fallback)        → the subtask's K slice × case × complexity
     *     (the slice already folds in priority).
     * case is the SUBTASK's own (a rework subtask carries edit/redesign);
     * complexity + priority come from the parent's project (ops/Resp parents
     * get complexity 1.0 — see {@see complexityMultiplier}).
     */
    public function actualHoursRawForSubtask(Subtask $sub): float
    {
        $parent = $sub->parent;
        if (! $parent) {
            return 0.0;
        }

        $caseF      = $this->caseFactor($sub->case ?? 'Normal');
        $complexity = $this->complexityMultiplier($parent);
        $slice      = (float) ($sub->expected_hours ?? 0);

        $parentActualBase = $this->actualBaseHours($parent);
        $parentK          = (float) ($parent->expected_hours ?? 0);

        if ($parentActualBase !== null) {
            $priorityF = $this->priorityFactor($parent->workflow?->project?->priority ?? 'standard');
            // Normally the subtask's actual base is its K-proportional share of
            // the parent's actual base. But a legitimate phase TSR can have a
            // real actual_hours estimate while being billed K = 0 (expect_hours
            // 0) — then slice/parentK is undefined, so split the parent actual
            // base equally across the original subtasks (same 1/n basis as
            // rebalanceFor; reworks excluded) instead of collapsing to 0.
            if ($parentK > 0) {
                $subActualBase = $parentActualBase * ($slice / $parentK);
            } else {
                $n = Subtask::where('task_id', $parent->id)
                    ->whereNull('reworked_from_id')
                    ->count();
                $subActualBase = $n > 0 ? $parentActualBase / $n : 0.0;
            }
            return $subActualBase * $caseF * $priorityF * $complexity;
        }

        return $slice * $caseF * $complexity;
    }

    /**
     * KPI Point per the master-sheet formula (column O) plus the task-level
     * case factor that the firm wants reflected in engineer scoring:
     *
     *   KPI = Baseline × 4 × [ 1 + (Area − 400) / 800 ] × TSR.factor × case
     *
     *   - Baseline    = tsrs.expect_hours
     *   - TSR.factor  = tsrs.factor (column H in the sheet, defaults to 1.0)
     *   - case        = factors.case lookup (Normal 1.00 · edit 0.27 · redesign 0.79)
     *
     * The base formula is the sheet's. The case multiplier extends it: when
     * a task drops to edit/redesign, the 4-rule case factor scales K down,
     * and we mirror that drop in KPI so engineer scoring tracks the reduced
     * scope. Normal (1.00) is the ideal case and leaves KPI unchanged.
     *
     * Edge cases mirror the sheet's IF/IF/ELSE ladder:
     *   - tsr method "leave" → null (no KPI for paid leave / off-day tasks)
     *   - project area === -1 (sentinel "-") → Baseline × 4
     *       (the sheet's IF(M="-", I*4) branch drops every multiplier — H,
     *       area AND case — so the task is scored on raw baseline only)
     *   - project area missing / 0 → Baseline × 4 × TSR.factor × case
     *       (sheet's M="" branch collapses algebraically to the area=400
     *       result; the outer ×2 cancels the −0.5 from (0−400)/800 — NOT a
     *       2× penalty as an older revision of this docblock claimed)
     */
    public function kpiPoint(WorkflowTask $task): ?float
    {
        return $this->kpiPointRaw(
            (float) ($task->tsr?->expect_hours ?? 0),
            (float) ($task->tsr?->factor ?? 1.0),
            (string) ($task->case ?? 'Normal'),
            $task->workflow?->project?->area,
            (string) ($task->tsr?->method ?? '')
        );
    }

    /**
     * The KPI Point formula on raw inputs — the single source of truth shared
     * by workflow tasks (kpiPoint above) and TSR-linked ad-hoc extras, which
     * have no project (area null) and no case (Normal). Mirrors the sheet's
     * column-O IF ladder exactly.
     *
     * @param  string    $case   workflow_tasks.case value (Normal/edit/redesign)
     * @param  int|null  $area   projects.area: null/0 → no-area branch, -1 → "—"
     *                           sentinel (strips every multiplier), >0 → linear.
     */
    public function kpiPointRaw(float $baseline, float $tsrFactor, string $case, ?int $area, string $method): ?float
    {
        if ($baseline <= 0) {
            return null;
        }
        if (strtolower($method) === 'leave') {
            return null;
        }

        $scale = (float) config('factors.kpi.scale', 4);
        $base  = $baseline * $scale;

        // "-" sentinel: project explicitly says area doesn't apply. The
        // sheet's M="-" branch strips every multiplier — keep parity here.
        if ($area === -1) {
            return round($base, 2);
        }

        $caseFactor = $this->caseFactor($case !== '' ? $case : 'Normal');

        // Area missing / zero — sheet collapses this to the area=400 result.
        // (This is also the branch every ad-hoc extra takes — no project.)
        if ($area === null || $area <= 0) {
            return round($base * $tsrFactor * $caseFactor, 2);
        }

        $areaBase = (float) config('factors.kpi.area_baseline', 400);
        $areaSpan = (float) config('factors.kpi.area_span', 800);
        $areaAdj  = 1 + (((float) $area - $areaBase) / $areaSpan);

        return round($base * $areaAdj * $tsrFactor * $caseFactor, 2);
    }

    /**
     * Expected Time (column L) — KPI Point ÷ scale, with a fallback for
     * "leave" / unbaselined tasks so the engineer's row never blanks out.
     */
    public function expectedTimeFromKpi(WorkflowTask $task): float
    {
        $kpi   = $this->kpiPoint($task);
        $scale = (float) config('factors.kpi.scale', 4);

        if ($kpi === null) {
            return (float) config('factors.kpi.fallback_hours', 8);
        }

        return round($kpi / $scale, 2);
    }

    public function breakdown(WorkflowTask $task): array
    {
        $project = $task->workflow?->project;
        $client  = $this->clientFactor($task);
        $cmplx   = $this->complexityMultiplier($task);

        return [
            'case'       => $this->caseFactor($task->case ?? 'Normal'),
            'priority'   => $this->priorityFactor($project?->priority ?? 'standard'),
            'lod'        => $this->lodFactor($project?->lod ?? config('factors.lod.baseline')),
            'area'       => $this->areaFactor($project?->area ?? config('factors.area.baseline')),
            'client'     => $client,
            'complexity' => $cmplx,
            'total'      => $client * $cmplx,
        ];
    }

    private function lookup(string $key, ?array $lookup, float $default): float
    {
        return (float) ($lookup[$key] ?? $default);
    }

    private function interpolate(int $value, array $lookup): float
    {
        $keys = array_map('intval', array_keys($lookup));
        sort($keys);

        if ($value <= $keys[0]) {
            return (float) $lookup[$keys[0]];
        }

        if ($value >= end($keys)) {
            return (float) $lookup[end($keys)];
        }

        foreach ($keys as $i => $k) {
            $next = $keys[$i + 1] ?? null;
            if ($next !== null && $value >= $k && $value <= $next) {
                $lo = (float) $lookup[$k];
                $hi = (float) $lookup[$next];
                $t  = ($value - $k) / ($next - $k);
                return $lo + ($hi - $lo) * $t;
            }
        }

        return 1.0;
    }
}
