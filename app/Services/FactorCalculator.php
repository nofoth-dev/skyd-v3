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
