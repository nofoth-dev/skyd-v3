<?php

namespace App\Http\Controllers;

use App\Models\AdHocTask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\WorkflowTask;
use App\Services\FactorCalculator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

class ReportController extends Controller
{
    public function __construct(private FactorCalculator $factor) {}

    public function index(): View
    {
        // Reports show cross-employee performance data, so they're for managers
        // and finance only. Engineers/freelancers shouldn't see their peers' KPIs.
        if (! Auth::user()?->hasRole('admin', 'pm', 'finance')) {
            throw new AuthorizationException('Only admin, PM or finance can view performance reports.');
        }

        return view('reports', [
            'employees'    => $this->employeePerformance(),
            'topDelays'    => $this->topDelayedTasks(),
            'tsrOverruns'  => $this->tsrOverruns(),
            'totals'       => $this->portfolioTotals(),
        ]);
    }

    /**
     * Per-engineer performance roll-up.
     *
     * One row per user who has any assigned tasks. KPI is summed only over
     * main tasks (subtasks inherit the parent's KPI, so adding subtask rows
     * would double-count — see CLAUDE.md). Delay metrics use the persisted
     * `delay_working_days` field that the scheduler writes on save.
     */
    private function employeePerformance(): array
    {
        $tasks = WorkflowTask::query()
            ->whereNotNull('assigned_to')
            ->with(['tsr:id,name,expect_hours,method', 'workflow.project:id,area'])
            ->get();

        // Ad-hoc tasks live outside the workflow pipeline but still count
        // toward the employee's KPI (the user explicitly wanted internal
        // errands / R&D spikes / leave logging to land in the same total).
        // Grouped here so the per-user roll-up below can fold them in.
        $extrasByUser = AdHocTask::query()
            ->whereNotNull('assigned_to')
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
     * 25 worst-delayed open or in-progress tasks right now.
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
     */
    private function tsrOverruns(): array
    {
        $completed = WorkflowTask::query()
            ->whereNotNull('tsr_id')
            ->where('status', 'done')
            ->get(['id', 'tsr_id', 'delay_working_days'])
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

            $rows[] = [
                'id'             => (int) $tsr->id,
                'name'           => $tsr->name,
                'baseline_hours' => $tsr->expect_hours,
                'completed'      => $group->count(),
                'avg_delay'      => $avg,
                'late_count'     => $late->count(),
                'late_rate'      => round($late->count() / $delays->count() * 100),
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
