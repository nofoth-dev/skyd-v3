<?php

namespace App\Services;

use App\Models\Subtask;
use App\Models\WorkflowTask;

/**
 * Per-(TSR, employee) average DELAY — the "how late is this person, on THIS task
 * type specifically" signal that drives the Coordination next-task picker and the
 * StartAssignment ranking (someone can be sharp on one TSR yet chronically late
 * on another). Averages stored delay_working_days (column S, working days past
 * the client-promised P) across every DONE task + subtask of that TSR.
 *
 * NB: a tsr_id is either main-kind or subtask-kind in the catalog, never both, so
 * pooling WorkflowTask + Subtask rows by raw tsr_id never blends two different
 * task types. reworked_from_id rows (re-do work) are excluded so a long
 * edit/redesign doesn't inflate an engineer's average for an upcoming clean run —
 * we rank on first-pass performance.
 */
class DelayStats
{
    /**
     * @return array<string, array<string, array{avg: float|null, count: int}>>
     *               [tsrId][userId] => ['avg' => float|null, 'count' => int]
     */
    public function byTsrUser(): array
    {
        $agg = []; // "tsrId|userId" => ['sum' => float, 'count' => int]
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
}
