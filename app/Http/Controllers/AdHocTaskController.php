<?php

namespace App\Http\Controllers;

use App\Models\AdHocTask;
use App\Models\client;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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
