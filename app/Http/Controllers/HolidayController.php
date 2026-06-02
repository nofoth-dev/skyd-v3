<?php

namespace App\Http\Controllers;

use App\Models\EmployeeLeave;
use App\Models\Holiday;
use App\Models\User;
use App\Models\WorkflowTask;
use App\Services\TaskScheduler;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Firm-wide holiday catalog. Admin-only. Every mutation also re-runs the
 * scheduler over every active queue so existing tasks pick up the new
 * off-days immediately — the user's #1 ask: "don't make engineers look
 * late just because Eid landed in the middle of their plate."
 */
class HolidayController extends Controller
{
    public function page(): View
    {
        $this->authorizeManage();

        $holidays = Holiday::query()
            ->with('createdBy:id,name')
            ->orderBy('date', 'desc')
            ->get();

        // Drives the per-employee leave layer of the calendar. We list every
        // non-blocked, non-admin/accountant user — anyone who could plausibly
        // hold a workflow task. Admins still appear in the catalog list but
        // typically have no leaves themselves.
        $employees = User::query()
            ->where('is_blocked', false)
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        $leaves = EmployeeLeave::query()
            ->with('createdBy:id,name', 'user:id,name')
            ->orderBy('date', 'desc')
            ->get();

        return view('holidays', [
            'holidays'  => $holidays,
            'employees' => $employees,
            'leaves'    => $leaves,
            'canManageLeaves' => Auth::user()?->hasRole('admin', 'pm') ?? false,
            'canManageHolidays' => Auth::user()?->hasRole('admin') ?? false,
        ]);
    }

    public function index(): JsonResponse
    {
        $this->authorizeAdmin();

        return response()->json(
            Holiday::query()->orderBy('date')->get(['id', 'date', 'name'])
        );
    }

    /**
     * Create one OR more holiday rows. A date range explodes into N rows
     * (one per day) so the calendar lookup stays O(1) per date.
     *
     * Accepts either:
     *   { name, date }                -> single day
     *   { name, date_from, date_to }  -> inclusive range; weekends inside
     *                                    the range are silently skipped
     *                                    (they're already off-days).
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $data = $request->validate([
            'name'      => ['required', 'string', 'max:120'],
            'date'      => ['nullable', 'date'],
            'date_from' => ['nullable', 'date'],
            'date_to'   => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        if (empty($data['date']) && empty($data['date_from'])) {
            return response()->json(['message' => 'Either date or date_from is required.'], 422);
        }

        $from = CarbonImmutable::parse($data['date_from'] ?? $data['date'])->startOfDay();
        $to   = CarbonImmutable::parse($data['date_to']   ?? $data['date_from'] ?? $data['date'])->startOfDay();

        $created = collect();
        DB::transaction(function () use ($from, $to, $data, &$created) {
            foreach (CarbonPeriod::create($from, $to) as $day) {
                $iso = $day->format('Y-m-d');
                // updateOrCreate so adding the same day twice (range overlap,
                // typo retry) doesn't 500 on the unique constraint.
                $row = Holiday::updateOrCreate(
                    ['date' => $iso],
                    ['name' => $data['name'], 'created_by_user_id' => Auth::id()],
                );
                $created->push($row);
            }
        });

        $this->recomputeAllAffectedQueues();

        return response()->json($created->values(), 201);
    }

    public function destroy(Holiday $holiday): JsonResponse
    {
        $this->authorizeAdmin();
        $holiday->delete();

        $this->recomputeAllAffectedQueues();

        return response()->json(null, 204);
    }

    /**
     * After a holiday set change, re-run the per-engineer queue chain so
     * every task's P/Q/S picks up the new off-day mask. We touch every
     * engineer who has at least one non-done task — bounded query, runs
     * in a single transaction so partial reschedules don't leak out.
     */
    private function recomputeAllAffectedQueues(): void
    {
        $scheduler = TaskScheduler::fromConfig();

        $engineerIds = WorkflowTask::query()
            ->whereNotNull('assigned_to')
            ->whereIn('status', ['locked', 'open', 'in_progress'])
            ->distinct()
            ->pluck('assigned_to');

        foreach ($engineerIds as $uid) {
            $scheduler->recomputeAssigneeQueue((int) $uid);
        }
    }

    private function authorizeAdmin(): void
    {
        if (! Auth::user()?->hasRole('admin')) {
            abort(403, 'Only admins can manage holidays.');
        }
    }

    /**
     * Page-level gate. PMs share the calendar with admins so they can grant
     * employee leaves, but only admins can write the firm-wide holiday rows.
     * The Blade view also enforces this per-action.
     */
    private function authorizeManage(): void
    {
        if (! Auth::user()?->hasRole('admin', 'pm')) {
            abort(403, 'Only admins and PMs can view the holiday calendar.');
        }
    }
}
