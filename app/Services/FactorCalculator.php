<?php

namespace App\Services;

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
             * $this->priorityFactor($project?->priority ?? $project?->client?->priority ?? 'standard');
    }

    /**
     * Extra multiplier applied on top of client hours to get the *actual*
     * effort the assignee will spend (column Q chain).
     */
    public function complexityMultiplier(WorkflowTask $task): float
    {
        $project = $task->workflow?->project;

        return $this->lodFactor($project?->lod ?? config('factors.lod.baseline'))
             * $this->areaFactor($project?->area ?? config('factors.area.baseline'));
    }

    public function clientHours(float $baseHours, WorkflowTask $task): float
    {
        return round($baseHours * $this->clientFactor($task), 2);
    }

    public function actualHours(float $clientHours, WorkflowTask $task): float
    {
        return round($clientHours * $this->complexityMultiplier($task), 2);
    }

    /**
     * KPI Point per the master-sheet formula (column O):
     *
     *   KPI = Baseline × 4 × [ 1 + (Area − 400) / 800 ] × kpiCaseFactor
     *
     * Edge cases mirror the sheet's IF/IF/ELSE ladder:
     *   - tsr method "leave" → null (no KPI for paid leave / off-day tasks)
     *   - project area missing / 0 → Baseline × 4 × 2 (penalty fallback)
     *   - project area === -1 (sentinel for "-") → Baseline × 4 (no area, no case)
     *
     * Returns null when the task has no TSR baseline OR is a "leave" task.
     */
    public function kpiPoint(WorkflowTask $task): ?float
    {
        $baseline = (float) ($task->tsr?->expect_hours ?? 0);
        if ($baseline <= 0) {
            return null;
        }

        $method = strtolower((string) ($task->tsr?->method ?? ''));
        if ($method === 'leave') {
            return null;
        }

        $scale       = (float) config('factors.kpi.scale', 4);
        $base        = $baseline * $scale;
        $area        = $task->workflow?->project?->area;
        $areaBase    = (float) config('factors.kpi.area_baseline', 400);
        $areaSpan    = (float) config('factors.kpi.area_span', 800);
        $missingMult = (float) config('factors.kpi.missing_area_x', 2);

        // "-" sentinel: project explicitly says area doesn't apply.
        if ($area === -1) {
            return round($base, 2);
        }

        // Area missing / zero — fall back to the doubled baseline.
        if ($area === null || $area <= 0) {
            return round($base * $missingMult, 2);
        }

        $caseFactor = (float) (config("factors.kpi.case." . ($task->case ?? 'Normal')) ?? 1.0);
        $areaAdj    = 1 + (((float) $area - $areaBase) / $areaSpan);

        return round($base * $areaAdj * $caseFactor, 2);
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
            'priority'   => $this->priorityFactor($project?->priority ?? $project?->client?->priority ?? 'standard'),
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
