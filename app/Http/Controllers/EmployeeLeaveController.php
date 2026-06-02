<?php

namespace App\Http\Controllers;

use App\Models\EmployeeLeave;
use App\Services\TaskScheduler;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Per-employee leave catalog. Admin + PM. Every mutation re-runs the
 * scheduler over the affected engineer's queue so existing tasks pick up
 * the new off-days immediately — engineers shouldn't look late just because
 * their annual leave landed in the middle of their plate.
 */
class EmployeeLeaveController extends Controller
{
    /**
     * Create one OR more leave rows for a single user. A date range explodes
     * into N rows (one per day) so the per-user lookup stays O(1) per date.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'user_id'   => ['required', 'integer', 'exists:users,id'],
            'reason'    => ['nullable', 'string', 'max:160'],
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
                $row = EmployeeLeave::updateOrCreate(
                    ['user_id' => $data['user_id'], 'date' => $day->format('Y-m-d')],
                    ['reason' => $data['reason'] ?? null, 'created_by_user_id' => Auth::id()],
                );
                $created->push($row);
            }
        });

        TaskScheduler::fromConfig()->recomputeAssigneeQueue((int) $data['user_id']);

        return response()->json($created->values(), 201);
    }

    public function destroy(EmployeeLeave $leave): JsonResponse
    {
        $this->authorizeManage();

        $userId = (int) $leave->user_id;
        $leave->delete();

        TaskScheduler::fromConfig()->recomputeAssigneeQueue($userId);

        return response()->json(null, 204);
    }

    private function authorizeManage(): void
    {
        if (! Auth::user()?->hasRole('admin', 'pm')) {
            abort(403, 'Only admins and PMs can manage employee leaves.');
        }
    }
}
