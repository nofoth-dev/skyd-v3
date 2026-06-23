<?php

namespace App\Http\Controllers;

use App\Models\AdHocTask;
use App\Models\client;
use App\Models\Tsr;
use App\Models\User;
use App\Services\FactorCalculator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * CRUD + status flow for ad-hoc tasks.
 *
 * Permissions mirror WorkflowTaskController:
 *   - admin / pm  → full CRUD, can assign anyone
 *   - assignee    → may only PATCH `employee_status` on their own row
 *   - everyone else (BD / accountant / others) → read-only via list/show
 */
class AdHocTaskController extends Controller
{
    private function canManage(): bool
    {
        return Auth::user()?->hasRole('admin', 'pm') ?? false;
    }

    /**
     * Reject assigning an extra to a role that can't own work (mirrors
     * WorkflowTaskController::assertAssigneeRoleFits) — otherwise a BD or a
     * non-finance accountant could be put on a task and ReportController would
     * credit KPI hours to the wrong role.
     */
    private function assertAssigneeRoleFits(?int $assigneeId, ?int $tsrId): void
    {
        if (! $assigneeId) {
            return;
        }
        $user = User::with('secondaryRoles')->find($assigneeId);
        if (! $user) {
            return;
        }
        $tsr = $tsrId ? Tsr::find($tsrId) : null;
        $isAccountantTask = $tsr && in_array(strtolower((string) $tsr->method), ['finance', 'accounting'], true);
        $allowed = $isAccountantTask
            ? ['engineer', 'freelancer', 'pm', 'admin', 'accountant']
            : ['engineer', 'freelancer', 'pm', 'admin'];

        if (! $user->hasRole(...$allowed)) {
            throw ValidationException::withMessages([
                'assigned_to' => "{$user->name} ({$user->role}) can't own an extra task. Pick an engineer, freelancer or PM"
                    . ($isAccountantTask ? ' (or accountant for finance/accounting tasks)' : '') . '.',
            ]);
        }
    }

    /**
     * KPI for an extra. An explicit numeric value always wins (the form's
     * auto-fill, or a manual override). Otherwise it's computed:
     *   - from a TSR  → the same KPI Point formula as a workflow task, on the
     *     TSR baseline × factor (extras have no project ⇒ no area, case Normal).
     *   - free-form   → Client h × kpi_scale (so Expected h = Client h).
     * `$existing` supplies the fallback tsr_id / client_hours on an update
     * where the request didn't resend them.
     */
    private function resolveKpi(array $data, ?AdHocTask $existing = null): ?float
    {
        if (array_key_exists('kpi_point', $data) && $data['kpi_point'] !== null) {
            return (float) $data['kpi_point'];
        }

        $scale = (float) config('factors.kpi.scale', 4);
        $tsrId = array_key_exists('tsr_id', $data) ? $data['tsr_id'] : $existing?->tsr_id;

        if (! empty($tsrId) && ($tsr = Tsr::find($tsrId))) {
            return app(FactorCalculator::class)->kpiPointRaw(
                (float) $tsr->expect_hours,
                (float) ($tsr->factor ?? 1.0),
                'Normal',          // extras carry no case
                null,              // …and no project ⇒ no area
                (string) $tsr->method
            );
        }

        $clientHours = array_key_exists('client_hours', $data)
            ? (float) $data['client_hours']
            : (float) ($existing?->client_hours ?? 0);

        return round($clientHours * $scale, 2);
    }

    public function index(): JsonResponse
    {
        $user = Auth::user();
        if (! $user) {
            throw new AuthorizationException('Auth required.');
        }

        // Non-managers see their own queue only — peer ad-hoc work isn't
        // theirs to inspect.
        $query = AdHocTask::with(['assignee:id,name,role', 'tsr:id,name', 'client:id,name,status'])->latest('assigned_date');
        if (! $this->canManage()) {
            $query->where('assigned_to', $user->id);
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManage()) {
            throw new AuthorizationException('Only admin or PM can create ad-hoc tasks.');
        }

        $data = $request->validate([
            'name'            => ['required', 'string', 'max:255'],
            'description'     => ['nullable', 'string'],
            // Inline "new prospect" — created when no existing client_id is sent.
            'new_client_name'  => ['nullable', 'string', 'max:255'],
            'new_client_email' => ['nullable', 'email', 'max:255'],
            'new_client_phone' => ['nullable', 'string', 'max:50'],
            'assigned_to'     => ['nullable', 'exists:users,id'],
            'client_id'       => ['nullable', 'exists:clients,id'],
            'tsr_id'          => ['nullable', 'exists:tsrs,id'],
            'client_hours'    => ['nullable', 'numeric', 'min:0'],
            'actual_hours'    => ['nullable', 'numeric', 'min:0'],
            'kpi_point'       => ['nullable', 'numeric'],
            'assigned_date'   => ['nullable', 'date'],
            'status'          => ['sometimes', Rule::in(['open', 'in_progress', 'done', 'cancelled'])],
            'employee_status' => ['sometimes', Rule::in(['to_do', 'in_progress', 'done'])],
        ]);

        // Reject an assignee whose role can't own work (e.g. a BD, or a
        // non-finance accountant) — same rule as workflow tasks.
        $this->assertAssigneeRoleFits($data['assigned_to'] ?? null, $data['tsr_id'] ?? null);

        // Auto-score the extra: from the TSR if one is picked, else Client h × 4.
        $data['kpi_point'] = $this->resolveKpi($data);

        // Inline "new prospect": when no existing client is picked but new
        // prospect details were typed, create the prospect client and link it.
        // Wrapped in a transaction so a failed task insert never leaves an
        // orphaned phantom prospect on the roster.
        $task = DB::transaction(function () use ($data) {
            if (empty($data['client_id']) && ! empty($data['new_client_name'])) {
                $prospect = client::create([
                    'name'   => $data['new_client_name'],
                    'email'  => $data['new_client_email'] ?? null,
                    'phone'  => $data['new_client_phone'] ?? null,
                    'status' => 'prospect',
                ]);
                $data['client_id'] = $prospect->id;
            }
            unset($data['new_client_name'], $data['new_client_email'], $data['new_client_phone']);

            return AdHocTask::create($data);
        });

        return response()->json(
            $task->load(['assignee:id,name,role', 'tsr:id,name', 'client:id,name,status']),
            201
        );
    }

    public function show(AdHocTask $adHocTask): JsonResponse
    {
        // Mirror index()'s scoping: non-managers may only read their OWN extra
        // (otherwise any authenticated user could GET another employee's hours/
        // KPI + the eager-loaded client/prospect contact details).
        $user = Auth::user();
        if (! $this->canManage() && (int) $adHocTask->assigned_to !== (int) ($user?->id)) {
            throw new AuthorizationException('You can only view your own extra tasks.');
        }

        return response()->json($adHocTask->load(['assignee:id,name,role', 'tsr:id,name', 'client:id,name,status']));
    }

    public function update(Request $request, AdHocTask $adHocTask): JsonResponse
    {
        $user       = Auth::user();
        $isManager  = $this->canManage();
        $isAssignee = $user && (int) $adHocTask->assigned_to === (int) $user->id;

        // Assignee may only touch their own employee_status, and only while
        // the task is still active. Same shape as WorkflowTaskController so
        // engineer flows behave identically across the two task types.
        if (! $isManager) {
            if (! $isAssignee) {
                throw new AuthorizationException('Only the assigned employee can update their status.');
            }
            if ($adHocTask->employee_status === 'done') {
                throw new AuthorizationException('Task is already marked done.');
            }
            $data = $request->validate([
                'employee_status' => ['required', Rule::in(['to_do', 'in_progress', 'done'])],
            ]);
            $adHocTask->update($data);
            return response()->json($adHocTask->fresh()->load(['assignee:id,name,role', 'tsr:id,name', 'client:id,name,status']));
        }

        $data = $request->validate([
            'name'            => ['sometimes', 'string', 'max:255'],
            'description'     => ['nullable', 'string'],
            'assigned_to'     => ['nullable', 'exists:users,id'],
            'client_id'       => ['nullable', 'exists:clients,id'],
            'tsr_id'          => ['nullable', 'exists:tsrs,id'],
            'client_hours'    => ['nullable', 'numeric', 'min:0'],
            'actual_hours'    => ['nullable', 'numeric', 'min:0'],
            'kpi_point'       => ['nullable', 'numeric'],
            'assigned_date'   => ['nullable', 'date'],
            'status'          => ['sometimes', Rule::in(['open', 'in_progress', 'done', 'cancelled'])],
            'employee_status' => ['sometimes', Rule::in(['to_do', 'in_progress', 'done'])],
        ]);

        // Re-validate the (possibly new) assignee against the (possibly new) TSR.
        // Fall back to the row's current values for whichever field isn't being
        // touched, so a name-only edit doesn't re-trip on an already-set owner.
        $this->assertAssigneeRoleFits(
            array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $adHocTask->assigned_to,
            array_key_exists('tsr_id', $data) ? $data['tsr_id'] : $adHocTask->tsr_id,
        );

        // Re-score only when a KPI input is actually in play (TSR swap, Client h
        // edit, or an explicit kpi_point) — a name-only edit leaves KPI alone.
        if (array_key_exists('tsr_id', $data) || array_key_exists('client_hours', $data) || array_key_exists('kpi_point', $data)) {
            $data['kpi_point'] = $this->resolveKpi($data, $adHocTask);
        }

        $adHocTask->update($data);
        return response()->json($adHocTask->fresh()->load(['assignee:id,name,role', 'tsr:id,name', 'client:id,name,status']));
    }

    public function destroy(AdHocTask $adHocTask): JsonResponse
    {
        if (! $this->canManage()) {
            throw new AuthorizationException('Only admin or PM can delete ad-hoc tasks.');
        }
        $adHocTask->delete();
        return response()->json(null, 204);
    }
}
