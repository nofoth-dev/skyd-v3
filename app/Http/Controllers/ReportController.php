<?php

namespace App\Http\Controllers;

use App\Models\AdHocTask;
use App\Models\client as ClientModel;
use App\Models\Project;
use App\Models\TaskCaseRequest;
use App\Models\Tsr;
use App\Models\User;
use App\Models\WorkflowTask;
use App\Services\FactorCalculator;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class ReportController extends Controller
{
    public function __construct(private FactorCalculator $factor) {}

    public function index(Request $request): View
    {
        // Reports show cross-employee performance data — admin/PM run the
        // team, business developer reads them for client/sales context. Other
        // roles (engineer, freelancer, accountant) shouldn't see peer KPIs.
        if (! Auth::user()?->hasRole('admin', 'pm', 'business developer')) {
            throw new AuthorizationException('Only admin, PM or business developer can view performance reports.');
        }

        $range = $this->resolvePeriod($request);

        return view('reports', [
            // filter chrome
            'range'        => $range,
            'periodKey'    => $range['key'],
            'periodLabel'  => $range['label'],

            // current-snapshot blocks (lifecycle, mix — not period-bounded)
            'totals'       => $this->portfolioTotals(),
            'statusMix'    => $this->projectStatusMix(),
            'methodMix'    => $this->tsrMethodMix($range),

            // period-bounded analytics
            'hero'         => $this->heroKpis($range),
            'throughput'   => $this->throughputSeries($range),
            'workload'     => $this->workloadByEngineer($range),
            'clients'      => $this->clientPortfolio($range),
            'projects'     => $this->projectHealth(),
            'caseRequests' => $this->caseRequestStats($range),

            // Period-bounded too (used to be unbounded "lifetime" loads —
            // for a multi-year firm those queries pulled tens of thousands
            // of task rows on every report view). Bounded keeps the report
            // honest to the filter chip + caps query weight.
            'employees'    => $this->employeePerformance($range),
            'topDelays'    => $this->topDelayedTasks(),
            'tsrOverruns'  => $this->tsrOverruns($range),
        ]);
    }

    // ────────────────────────────────────────────────────────────────────────
    // Filter resolution
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Resolve ?period= / ?from= / ?to= into a normalized window.
     *
     * Default: last 90 days. Custom range honored when both ?from & ?to are
     * valid ISO dates. Returns also the immediately-preceding window so the
     * hero KPIs can show Δ vs prior period (e.g. last 30 days vs the 30 days
     * before that).
     *
     * @return array{key:string,label:string,from:CarbonImmutable,to:CarbonImmutable,prevFrom:CarbonImmutable,prevTo:CarbonImmutable}
     */
    private function resolvePeriod(Request $request): array
    {
        $now    = CarbonImmutable::now();
        $period = (string) $request->query('period', '90d');
        $from   = $request->query('from');
        $to     = $request->query('to');

        // Custom range overrides the preset when both ends parse.
        if ($from && $to) {
            try {
                $fromC = CarbonImmutable::parse($from)->startOfDay();
                $toC   = CarbonImmutable::parse($to)->endOfDay();
                if ($toC->lessThan($fromC)) {
                    [$fromC, $toC] = [$toC->startOfDay(), $fromC->endOfDay()];
                }
                $span = max(1, $fromC->diffInDays($toC));
                return [
                    'key'      => 'custom',
                    'label'    => $fromC->format('d M Y') . ' → ' . $toC->format('d M Y'),
                    'from'     => $fromC,
                    'to'       => $toC,
                    'prevFrom' => $fromC->subDays((int) $span + 1)->startOfDay(),
                    'prevTo'   => $fromC->subDay()->endOfDay(),
                ];
            } catch (\Throwable) {
                // fall through to preset
            }
        }

        return match ($period) {
            '7d'   => $this->window($now->subDays(6)->startOfDay(),  $now->endOfDay(), '7d',  'Last 7 days'),
            '30d'  => $this->window($now->subDays(29)->startOfDay(), $now->endOfDay(), '30d', 'Last 30 days'),
            'qtr'  => $this->window($now->startOfQuarter(),          $now->endOfDay(), 'qtr', 'This quarter'),
            'ytd'  => $this->window($now->startOfYear(),             $now->endOfDay(), 'ytd', 'Year to date'),
            'all'  => $this->window(CarbonImmutable::parse('2000-01-01'), $now->endOfDay(), 'all', 'All time'),
            default => $this->window($now->subDays(89)->startOfDay(), $now->endOfDay(), '90d', 'Last 90 days'),
        };
    }

    private function window(CarbonImmutable $from, CarbonImmutable $to, string $key, string $label): array
    {
        $span = max(1, $from->diffInDays($to));
        return [
            'key'      => $key,
            'label'    => $label,
            'from'     => $from,
            'to'       => $to,
            'prevFrom' => $from->subDays((int) $span + 1)->startOfDay(),
            'prevTo'   => $from->subDay()->endOfDay(),
        ];
    }

    // ────────────────────────────────────────────────────────────────────────
    // Hero KPIs (with period-over-period deltas)
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Four hero numbers, each with a delta vs the immediately-preceding
     * window of the same length. We grade:
     *   - tasks completed in window
     *   - on-time rate of completions in window
     *   - Σ KPI earned in window (workflow + ad-hoc)
     *   - avg delay (working days) on completions in window
     */
    private function heroKpis(array $range): array
    {
        $cur  = $this->kpiSlice($range['from'], $range['to']);
        $prev = $this->kpiSlice($range['prevFrom'], $range['prevTo']);

        return [
            'current'  => $cur,
            'previous' => $prev,
            'delta'    => [
                'completed'   => $this->delta($cur['completed'],   $prev['completed']),
                'on_time'     => $this->deltaSigned($cur['on_time_rate'], $prev['on_time_rate']),
                'kpi'         => $this->delta($cur['kpi_total'],   $prev['kpi_total']),
                'avg_delay'   => $this->deltaSigned($cur['avg_delay'], $prev['avg_delay']),
            ],
        ];
    }

    private function kpiSlice(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $done = WorkflowTask::query()
            ->where('status', 'done')
            ->whereBetween('completed_at', [$from, $to])
            ->get(['id', 'tsr_id', 'case', 'expected_hours', 'workflow_id', 'delay_working_days']);

        // KPI sum needs project area + tsr to flow through FactorCalculator.
        $done->load(['tsr:id,name,expect_hours,method', 'workflow.project:id,area']);

        $kpiTotal = 0.0;
        foreach ($done as $t) {
            $kpi = $this->factor->kpiPoint($t);
            if ($kpi !== null) {
                $kpiTotal += (float) $kpi;
            }
        }

        // Fold in ad-hoc completions — same rule as employeePerformance() so
        // the hero strip stays consistent with the per-engineer table.
        $extras = AdHocTask::query()
            ->where('status', 'done')
            ->whereBetween('completed_at', [$from, $to])
            ->get(['id', 'kpi_point']);
        foreach ($extras as $e) {
            if ($e->kpi_point !== null) {
                $kpiTotal += (float) $e->kpi_point;
            }
        }

        $delays   = $done->pluck('delay_working_days')->filter(fn ($d) => $d !== null);
        $onTime   = $delays->filter(fn ($d) => (float) $d <= 0)->count();
        $onTimePct = $delays->count() ? round($onTime / $delays->count() * 100) : null;
        $avgDelay = $delays->count() ? round($delays->avg(), 2) : null;

        return [
            'completed'    => $done->count() + $extras->count(),
            'kpi_total'    => round($kpiTotal, 2),
            'on_time_rate' => $onTimePct,
            'avg_delay'    => $avgDelay,
        ];
    }

    /**
     * Percentage delta where positive is "more / better".
     * Returns null when the prior period has zero, so the UI can render "—".
     */
    private function delta(float $cur, float $prev): ?float
    {
        if ($prev == 0.0) {
            return $cur > 0 ? 100.0 : null;
        }
        return round((($cur - $prev) / $prev) * 100, 1);
    }

    /**
     * Absolute delta (signed). Used for metrics whose direction matters
     * but where a percentage doesn't read naturally — on-time % points and
     * working-day average delay.
     */
    private function deltaSigned(?float $cur, ?float $prev): ?float
    {
        if ($cur === null || $prev === null) {
            return null;
        }
        return round($cur - $prev, 2);
    }

    // ────────────────────────────────────────────────────────────────────────
    // Throughput chart (created vs completed per day)
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Daily counts of workflow tasks created vs completed over the window.
     * Buckets larger than ~60 days are aggregated by week so the SVG stays
     * readable; ≤ 60 stays daily.
     */
    private function throughputSeries(array $range): array
    {
        $from = $range['from'];
        $to   = $range['to'];
        $span = max(1, $from->diffInDays($to));

        $bucket = $span > 60 ? 'week' : 'day';

        // Bucket Carbon-side so the report is portable across MySQL /
        // Postgres / SQLite. The window is bounded by [$from, $to] and a
        // workflow task is light to pluck (just the date column), so the
        // in-PHP grouping doesn't dominate cost.
        $createdRows = WorkflowTask::query()
            ->whereBetween('created_at', [$from, $to])
            ->pluck('created_at')
            ->groupBy(fn ($d) => CarbonImmutable::parse($d)->format('Y-m-d'))
            ->map(fn ($g) => $g->count());

        $doneRows = WorkflowTask::query()
            ->where('status', 'done')
            ->whereBetween('completed_at', [$from, $to])
            ->pluck('completed_at')
            ->groupBy(fn ($d) => CarbonImmutable::parse($d)->format('Y-m-d'))
            ->map(fn ($g) => $g->count());

        $points = [];
        if ($bucket === 'day') {
            $cursor = $from->startOfDay();
            $end    = $to->startOfDay();
            while ($cursor->lessThanOrEqualTo($end)) {
                $k = $cursor->format('Y-m-d');
                $points[] = [
                    'label'     => $cursor->format('d M'),
                    'short'     => $cursor->format('d'),
                    'iso'       => $k,
                    'created'   => (int) ($createdRows[$k] ?? 0),
                    'completed' => (int) ($doneRows[$k] ?? 0),
                ];
                $cursor = $cursor->addDay();
            }
        } else {
            $cursor = $from->startOfWeek(CarbonImmutable::SUNDAY);
            $end    = $to->endOfWeek(CarbonImmutable::SATURDAY);
            while ($cursor->lessThanOrEqualTo($end)) {
                $weekEnd = $cursor->addDays(6);
                $created = 0; $done = 0;
                foreach (CarbonPeriod::create($cursor, $weekEnd) as $day) {
                    $k = $day->format('Y-m-d');
                    $created += (int) ($createdRows[$k] ?? 0);
                    $done    += (int) ($doneRows[$k] ?? 0);
                }
                $points[] = [
                    'label'     => $cursor->format('d M'),
                    'short'     => $cursor->format('d M'),
                    'iso'       => $cursor->format('Y-m-d'),
                    'created'   => $created,
                    'completed' => $done,
                ];
                $cursor = $cursor->addDays(7);
            }
        }

        return [
            'bucket' => $bucket,
            'points' => $points,
            'totals' => [
                'created'   => collect($points)->sum('created'),
                'completed' => collect($points)->sum('completed'),
            ],
        ];
    }

    // ────────────────────────────────────────────────────────────────────────
    // Workload by engineer (period-scoped)
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Σ KPI earned in window per engineer, with a done/open split so the
     * UI can render a stacked bar. Includes ad-hoc completions to match
     * the hero KPI.
     */
    private function workloadByEngineer(array $range): Collection
    {
        $tasks = WorkflowTask::query()
            ->whereNotNull('assigned_to')
            ->where(function ($q) use ($range) {
                // Open tasks dated into the window OR done tasks completed in it.
                $q->whereBetween('completed_at', [$range['from'], $range['to']])
                  ->orWhere(function ($q2) use ($range) {
                      $q2->whereIn('status', ['open', 'in_progress'])
                         ->whereBetween('assigned_date', [$range['from']->toDateString(), $range['to']->toDateString()]);
                  });
            })
            ->with(['tsr:id,name,expect_hours,method', 'workflow.project:id,area'])
            ->get();

        $byUser = $tasks->groupBy('assigned_to');

        $extras = AdHocTask::query()
            ->whereNotNull('assigned_to')
            ->where(function ($q) use ($range) {
                $q->whereBetween('completed_at', [$range['from'], $range['to']])
                  ->orWhereBetween('assigned_date', [$range['from']->toDateString(), $range['to']->toDateString()]);
            })
            ->get()
            ->groupBy('assigned_to');

        $userIds = collect($byUser->keys())->merge($extras->keys())->unique()->all();
        $users = User::whereIn('id', $userIds)->orderBy('name')->get(['id', 'name', 'role'])->keyBy('id');

        $rows = collect();
        foreach ($users as $uid => $u) {
            $doneKpi = 0.0;
            $openKpi = 0.0;
            $doneCount = 0; $openCount = 0;

            foreach ($byUser->get($uid, collect()) as $t) {
                $kpi = (float) ($this->factor->kpiPoint($t) ?? 0);
                if ($t->status === 'done') {
                    $doneKpi += $kpi;
                    $doneCount++;
                } else {
                    $openKpi += $kpi;
                    $openCount++;
                }
            }
            foreach ($extras->get($uid, collect()) as $e) {
                $kpi = (float) ($e->kpi_point ?? 0);
                if ($e->status === 'done') {
                    $doneKpi += $kpi;
                    $doneCount++;
                } else {
                    $openKpi += $kpi;
                    $openCount++;
                }
            }

            $rows->push([
                'id'         => (int) $uid,
                'name'       => $u->name,
                'role'       => $u->role,
                'done_kpi'   => round($doneKpi, 2),
                'open_kpi'   => round($openKpi, 2),
                'total_kpi'  => round($doneKpi + $openKpi, 2),
                'done_count' => $doneCount,
                'open_count' => $openCount,
            ]);
        }

        return $rows->sortByDesc('total_kpi')->values();
    }

    // ────────────────────────────────────────────────────────────────────────
    // Client portfolio
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Per-client roll-up across the whole catalog — # projects, # tasks,
     * Σ client hours promised, overdue task count, average delay. Sorted
     * by overdue count desc so the table reads as a watchlist.
     */
    private function clientPortfolio(array $range): Collection
    {
        $clients = ClientModel::query()
            ->with(['projects:id,client_id,status'])
            ->get(['id', 'name', 'priority']);

        // Pre-aggregate workflow_tasks by client_id for speed. All count/sum
        // columns are prefixed with workflow_tasks.* because the join
        // exposes projects.status too — bare `status` would be ambiguous.
        $taskAgg = WorkflowTask::query()
            ->join('workflows', 'workflows.id', '=', 'workflow_tasks.workflow_id')
            ->join('projects', 'projects.id', '=', 'workflows.project_id')
            ->selectRaw('projects.client_id, count(*) as tasks, sum(workflow_tasks.expected_hours) as hours, ' .
                        'sum(case when workflow_tasks.status = "done" then 1 else 0 end) as done, ' .
                        'sum(case when workflow_tasks.delay_working_days > 0 then 1 else 0 end) as overdue, ' .
                        'avg(workflow_tasks.delay_working_days) as avg_delay')
            ->groupBy('projects.client_id')
            ->get()
            ->keyBy('client_id');

        return $clients->map(function ($c) use ($taskAgg) {
            $agg = $taskAgg[$c->id] ?? null;
            $projectCount  = $c->projects->count();
            $activeProjects = $c->projects->whereIn('status', ['in_progress', 'issues'])->count();
            return [
                'id'              => (int) $c->id,
                'name'            => $c->name,
                'priority'        => $c->priority,
                'projects'        => $projectCount,
                'active_projects' => $activeProjects,
                'tasks'           => $agg ? (int) $agg->tasks : 0,
                'done'            => $agg ? (int) $agg->done  : 0,
                'overdue'         => $agg ? (int) $agg->overdue : 0,
                'hours'           => $agg ? round((float) $agg->hours, 1) : 0.0,
                'avg_delay'       => $agg && $agg->avg_delay !== null ? round((float) $agg->avg_delay, 2) : null,
            ];
        })
        ->sortByDesc(fn ($r) => [$r['overdue'], $r['tasks']])
        ->values();
    }

    // ────────────────────────────────────────────────────────────────────────
    // Project health
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Active project roll-up. Tasks done / total, max delay (worst row in
     * the project), avg delay, status. Sorted by overdue count desc so the
     * worst projects bubble up.
     *
     * Light query shape: a single aggregate over workflow_tasks keyed by
     * project_id replaces the old `Project::with('workflow.tasks')` that
     * pulled every task row for every active project. With 50 projects ×
     * 28 tasks, the previous shape dragged ~1,400 rows; now it's 2 queries
     * total (projects + the aggregate).
     */
    private function projectHealth(): Collection
    {
        $projects = Project::query()
            ->whereIn('status', ['in_progress', 'issues', 'hold'])
            ->with(['client:id,name'])
            ->get(['id', 'name', 'client_id', 'status', 'priority', 'area', 'lod']);

        if ($projects->isEmpty()) {
            return $projects;
        }

        $stats = WorkflowTask::query()
            ->join('workflows', 'workflows.id', '=', 'workflow_tasks.workflow_id')
            ->whereIn('workflows.project_id', $projects->pluck('id'))
            ->selectRaw('workflows.project_id as pid, '
                . 'count(*) as total, '
                . "sum(case when workflow_tasks.status = 'done' then 1 else 0 end) as done, "
                . 'sum(case when workflow_tasks.delay_working_days > 0 then 1 else 0 end) as overdue, '
                . 'max(workflow_tasks.delay_working_days) as max_delay, '
                . 'avg(workflow_tasks.delay_working_days) as avg_delay, '
                . 'sum(workflow_tasks.expected_hours) as hours')
            ->groupBy('workflows.project_id')
            ->get()
            ->keyBy('pid');

        return $projects->map(function ($p) use ($stats) {
            $s     = $stats->get($p->id);
            $total = (int) ($s->total ?? 0);
            $done  = (int) ($s->done ?? 0);
            return [
                'id'         => (int) $p->id,
                'name'       => $p->name,
                'client'     => $p->client?->name,
                'status'     => $p->status,
                'priority'   => $p->priority,
                'area'       => $p->area,
                'lod'        => $p->lod,
                'total'      => $total,
                'done'       => $done,
                'progress'   => $total > 0 ? round($done / $total * 100) : 0,
                'overdue'    => (int) ($s->overdue ?? 0),
                'max_delay'  => (float) ($s->max_delay ?? 0),
                'avg_delay'  => $s && $s->avg_delay !== null ? round((float) $s->avg_delay, 2) : null,
                'hours'      => round((float) ($s->hours ?? 0), 1),
            ];
        })
        ->sortByDesc(fn ($r) => [$r['overdue'], $r['max_delay']])
        ->values();
    }

    // ────────────────────────────────────────────────────────────────────────
    // Case-change requests
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Case-change traffic in the window — how many requests were filed,
     * what their disposition was, and the open queue right now. Useful
     * signal for "engineers are increasingly flipping tasks to redesign"
     * (i.e. the original quote was wrong).
     */
    private function caseRequestStats(array $range): array
    {
        $inWindow = TaskCaseRequest::query()
            ->whereBetween('created_at', [$range['from'], $range['to']])
            ->get(['id', 'status', 'to_case', 'created_at']);

        $approved = $inWindow->where('status', 'approved')->count();
        $rejected = $inWindow->where('status', 'rejected')->count();
        $pendingNow = TaskCaseRequest::where('status', 'pending')->count();

        $resolved = $approved + $rejected;
        $approvalRate = $resolved > 0 ? round($approved / $resolved * 100) : null;

        // Where engineers are pushing the slider — only edit/redesign are
        // request targets (Normal can only arrive by direct admin edit,
        // not via the request flow), so just the two columns are enough.
        $byTarget = $inWindow->groupBy('to_case')->map->count();

        return [
            'total'         => $inWindow->count(),
            'approved'      => $approved,
            'rejected'      => $rejected,
            'pending_now'   => $pendingNow,
            'approval_rate' => $approvalRate,
            'by_target'     => [
                'edit'     => (int) ($byTarget['edit']     ?? 0),
                'redesign' => (int) ($byTarget['redesign'] ?? 0),
            ],
        ];
    }

    // ────────────────────────────────────────────────────────────────────────
    // TSR method mix
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Share of completed-task client-hours by TSR method (Resp / waterfall
     * / agile / ops / Finance / leave / Client Meeting). Tells PMs which
     * methodologies the firm is actually spending time in — informative
     * when staffing or pricing the next quarter.
     */
    private function tsrMethodMix(array $range): array
    {
        $rows = WorkflowTask::query()
            ->join('tsrs', 'tsrs.id', '=', 'workflow_tasks.tsr_id')
            ->where('workflow_tasks.status', 'done')
            ->whereBetween('workflow_tasks.completed_at', [$range['from'], $range['to']])
            ->selectRaw('coalesce(tsrs.method, "—") as method, count(*) as c, sum(workflow_tasks.expected_hours) as h')
            ->groupBy('method')
            ->get();

        $palette = [
            'Resp'           => '#10b981', // emerald
            'waterfall'      => '#6366f1', // indigo
            'agile'          => '#a855f7', // violet
            'ops'            => '#f59e0b', // amber
            'Finance'        => '#38bdf8', // sky
            'leave'          => '#94a3b8', // slate
            'Client Meeting' => '#ec4899', // pink
            '—'              => '#cbd5e1', // muted
        ];

        $total = (float) max($rows->sum('h'), 1);
        return $rows->map(fn ($r) => [
            'method' => $r->method,
            'count'  => (int) $r->c,
            'hours'  => round((float) $r->h, 1),
            'pct'    => round((float) $r->h / $total * 100, 1),
            'color'  => $palette[$r->method] ?? '#cbd5e1',
        ])->sortByDesc('hours')->values()->all();
    }

    // ────────────────────────────────────────────────────────────────────────
    // Project status mix (current snapshot — drives the donut)
    // ────────────────────────────────────────────────────────────────────────

    private function projectStatusMix(): array
    {
        $rows = Project::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $meta = [
            'in_progress' => ['label' => 'In progress', 'color' => '#6366f1'],
            'issues'      => ['label' => 'Issues',      'color' => '#f43f5e'],
            'done'        => ['label' => 'Done',        'color' => '#10b981'],
            'hold'        => ['label' => 'Hold',        'color' => '#f59e0b'],
            'declined'    => ['label' => 'Declined',    'color' => '#94a3b8'],
        ];
        $out = [];
        foreach ($meta as $key => $m) {
            $out[] = ['key' => $key, 'label' => $m['label'], 'color' => $m['color'], 'count' => (int) ($rows[$key] ?? 0)];
        }
        return $out;
    }

    // ────────────────────────────────────────────────────────────────────────
    // Below: pre-existing roll-ups kept verbatim
    // ────────────────────────────────────────────────────────────────────────

    /**
     * Per-engineer performance roll-up.
     *
     * One row per user who has any assigned tasks. KPI is summed only over
     * main tasks (subtasks inherit the parent's KPI, so adding subtask rows
     * would double-count — see CLAUDE.md). Delay metrics use the persisted
     * `delay_working_days` field that the scheduler writes on save.
     *
     * Bounded by the report window via `updated_at` — without that bound,
     * a multi-year-old firm dragged every task it ever assigned on every
     * report view (tens of thousands of rows for nothing). We bound on
     * updated_at because a task that touched any field inside the window
     * is in scope: open work that's moving, completions, late edits.
     */
    private function employeePerformance(array $range): array
    {
        $tasks = WorkflowTask::query()
            ->whereNotNull('assigned_to')
            ->whereBetween('updated_at', [$range['from'], $range['to']])
            ->with(['tsr:id,name,expect_hours,method', 'workflow.project:id,area'])
            ->get();

        // Ad-hoc tasks live outside the workflow pipeline but still count
        // toward the employee's KPI (the user explicitly wanted internal
        // errands / R&D spikes / leave logging to land in the same total).
        // Grouped here so the per-user roll-up below can fold them in.
        // Same window bound as workflow tasks above — extras that haven't
        // moved in the window aren't part of "this period's performance".
        $extrasByUser = AdHocTask::query()
            ->whereNotNull('assigned_to')
            ->whereBetween('updated_at', [$range['from'], $range['to']])
            ->get()
            ->groupBy('assigned_to');

        $byUser = $tasks->groupBy('assigned_to');
        $userIds = array_unique(array_merge(
            $byUser->keys()->all(),
            $extrasByUser->keys()->all(),
        ));

        $users = User::query()
            ->whereIn('id', $userIds)
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->keyBy('id');

        $rows = [];
        foreach ($users as $userId => $user) {
            $userTasks  = $byUser->get($userId, collect());
            $userExtras = $extrasByUser->get($userId, collect());

            $done = $userTasks->where('status', 'done');
            $open = $userTasks->whereIn('status', ['open', 'in_progress']);

            // Workflow KPI (FactorCalculator) + ad-hoc raw KPI (manual entry
            // on each AdHocTask row). Extras don't go through any factor
            // math, just sum their `kpi_point` column.
            $kpiTotal = 0.0;
            foreach ($userTasks as $t) {
                $kpi = $this->factor->kpiPoint($t);
                if ($kpi !== null) {
                    $kpiTotal += (float) $kpi;
                }
            }
            $extrasKpi = 0.0;
            foreach ($userExtras as $e) {
                if ($e->kpi_point !== null) {
                    $extrasKpi += (float) $e->kpi_point;
                }
            }
            $kpiTotal += $extrasKpi;

            // Count extras in the lifecycle buckets so "total / done / open"
            // reflects everything the employee actually owns, not just the
            // workflow-side slice.
            $extrasDone = $userExtras->where('status', 'done')->count();
            $extrasOpen = $userExtras->whereIn('status', ['open', 'in_progress'])->count();

            // Two delay buckets so the page stops contradicting itself:
            //   - on-time rate is historical and only meaningful over finished
            //     tasks (you can't grade a task as on-time until it's done).
            //   - the delay aggregates (avg / max / late count) reach into
            //     open + in_progress tasks too, because the "Most delayed
            //     tasks" panel below the table shows those — and previously
            //     the per-engineer row read "AVG = —, LATE = 0" right next to
            //     a panel listing that same engineer with +45h overdue.
            //   - avg includes negative delays (early finishes) so an
            //     engineer who consistently finishes early gets a useful
            //     negative number instead of "—".
            $doneDelays = $done->pluck('delay_working_days')->filter(fn ($d) => $d !== null);
            $onTime     = $doneDelays->filter(fn ($d) => (float) $d <= 0)->count();
            $onTimeRate = $doneDelays->count() ? round($onTime / $doneDelays->count() * 100) : null;

            $allDelays = $userTasks
                ->whereIn('status', ['open', 'in_progress', 'done'])
                ->pluck('delay_working_days')
                ->filter(fn ($d) => $d !== null);
            $late      = $allDelays->filter(fn ($d) => (float) $d > 0);
            $avgDelay  = $allDelays->count() ? round($allDelays->avg(), 2) : null;
            $maxDelay  = $late->count() ? (float) $late->max() : 0.0;

            $rows[] = [
                'id'           => (int) $user->id,
                'name'         => $user->name,
                'role'         => $user->role,
                'total'        => $userTasks->count() + $userExtras->count(),
                'done'         => $done->count() + $extrasDone,
                'open'         => $open->count() + $extrasOpen,
                'kpi_total'    => round($kpiTotal, 2),
                'extras_kpi'   => round($extrasKpi, 2),
                'avg_delay'    => $avgDelay,
                'max_delay'    => $maxDelay,
                'late_count'   => $late->count(),
                'on_time_rate' => $onTimeRate, // null when nothing's finished yet
            ];
        }

        // Best performers (highest KPI) first; ties broken by lower avg delay.
        usort($rows, function ($a, $b) {
            if ($a['kpi_total'] === $b['kpi_total']) {
                return $a['avg_delay'] <=> $b['avg_delay'];
            }
            return $b['kpi_total'] <=> $a['kpi_total'];
        });

        return $rows;
    }

    /**
     * 25 worst-delayed tasks right now — across open, in-progress and done.
     * Done is intentionally included: a task that finished 5 days late is
     * still useful context for "where did our delivery slip?" reviews even
     * though it's off the active queue. Locked tasks are skipped (their
     * delay is by definition still 0).
     */
    private function topDelayedTasks(): array
    {
        return WorkflowTask::query()
            ->where('delay_working_days', '>', 0)
            ->whereIn('status', ['open', 'in_progress', 'done'])
            ->with([
                'assignee:id,name',
                'tsr:id,name',
                'workflow.project:id,name,client_id',
                'workflow.project.client:id,name',
            ])
            ->orderByDesc('delay_working_days')
            ->limit(25)
            ->get()
            ->map(fn ($t) => [
                'id'           => (int) $t->id,
                'name'         => $t->name,
                'project'      => $t->workflow?->project?->name,
                'project_id'   => $t->workflow?->project?->id,
                'client'       => $t->workflow?->project?->client?->name,
                'tsr'          => $t->tsr?->name,
                'assignee'     => $t->assignee?->name,
                'status'       => $t->status,
                'delay_days'   => (float) $t->delay_working_days,
                'expected_h'   => $t->expected_hours,
            ])
            ->all();
    }

    /**
     * TSRs whose tasks consistently overrun their plan. Computed as the
     * average delay across every **completed** task of that TSR. Filtered
     * to TSRs with ≥ 3 finished runs so single bad weeks don't dominate.
     * Now also annotates the case-mix per TSR — Normal/edit/redesign
     * share — so a high overrun avg can be cross-checked against "is
     * this TSR mostly being run as a redesign?".
     *
     * Bounded by completed_at within the reporting window — previously
     * loaded every completed task ever (unbounded growth as the firm
     * accumulates history). The 3-run threshold below still applies, just
     * scoped to "3 runs IN THIS WINDOW", which is the more honest signal.
     */
    private function tsrOverruns(array $range): array
    {
        $completed = WorkflowTask::query()
            ->whereNotNull('tsr_id')
            ->where('status', 'done')
            ->whereBetween('completed_at', [$range['from'], $range['to']])
            ->get(['id', 'tsr_id', 'case', 'delay_working_days'])
            ->groupBy('tsr_id');

        $tsrIds = $completed->keys()->all();
        $tsrs = Tsr::query()
            ->whereIn('id', $tsrIds)
            ->where('kind', 'main')
            ->get(['id', 'name', 'expect_hours'])
            ->keyBy('id');

        $rows = [];
        foreach ($completed as $tsrId => $group) {
            $tsr = $tsrs[$tsrId] ?? null;
            if (! $tsr || $group->count() < 3) {
                continue;
            }
            $delays = $group->pluck('delay_working_days')->filter(fn ($d) => $d !== null);
            if ($delays->isEmpty()) {
                continue;
            }
            $avg  = round($delays->avg(), 2);
            $late = $delays->filter(fn ($d) => (float) $d > 0);
            $cases = $group->groupBy('case')->map->count();

            $rows[] = [
                'id'             => (int) $tsr->id,
                'name'           => $tsr->name,
                'baseline_hours' => $tsr->expect_hours,
                'completed'      => $group->count(),
                'avg_delay'      => $avg,
                'late_count'     => $late->count(),
                'late_rate'      => round($late->count() / $delays->count() * 100),
                'normal'         => (int) ($cases['Normal']   ?? 0),
                'edit'           => (int) ($cases['edit']     ?? 0),
                'redesign'       => (int) ($cases['redesign'] ?? 0),
            ];
        }

        usort($rows, fn ($a, $b) => $b['avg_delay'] <=> $a['avg_delay']);

        return array_slice($rows, 0, 20);
    }

    private function portfolioTotals(): array
    {
        $base = WorkflowTask::query();
        return [
            'total'       => (clone $base)->count(),
            'done'        => (clone $base)->where('status', 'done')->count(),
            // Split "Open" into its two real states so the bar adds up to
            // Total. Previously the header showed Total=18 / Done=2 / Open=4
            // / Overdue=9 — 15, not 18, with users left guessing where the
            // missing rows lived (they were `locked` and `in_progress`).
            'open'        => (clone $base)->where('status', 'open')->count(),
            'in_progress' => (clone $base)->where('status', 'in_progress')->count(),
            'locked'      => (clone $base)->where('status', 'locked')->count(),
            // Overdue *overlaps* the open/in_progress/done buckets — it's a
            // health signal, not a state. Surfacing it separately is fine
            // as long as the labels make the overlap explicit.
            'overdue'     => (clone $base)->where('delay_working_days', '>', 0)->count(),
        ];
    }
}
