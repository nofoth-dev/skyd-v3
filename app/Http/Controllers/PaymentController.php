<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Project;
use App\Services\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Project payment ledger — managed by the accountant role (admin / pm also
 * have access for oversight). Engineers and freelancers don't touch this:
 * they can see if a project is financially complete via the project detail
 * page but can't add or modify rows.
 *
 * Marking an unreceived payment "received" auto-stamps received_at = now()
 * and received_by_user_id = current user. PATCHing received_at back to null
 * clears the audit user too.
 */
class PaymentController extends Controller
{
    /**
     * Writes (store / update / destroy / markReceived) — accountant only.
     * Admin/PM see the ledger but can't touch money figures.
     */
    private function authorizeManage(): void
    {
        if (! Auth::user()?->canManagePayments()) {
            throw new AuthorizationException('Only the accountant can create or modify payments.');
        }
    }

    /**
     * Read — admin/PM/accountant. Used by the index endpoint so admin
     * oversight dashboards still load even though they can't mutate.
     */
    private function authorizeView(): void
    {
        if (! Auth::user()?->canViewPayments()) {
            throw new AuthorizationException('Only admin, PM or accountant can view payments.');
        }
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeView();

        $projectId = $request->integer('project_id');

        $query = Payment::with(['receivedBy:id,name', 'project:id,name,client_id', 'project.client:id,name'])
            ->orderBy('project_id')
            ->orderBy('sort_order')
            ->orderBy('id');

        if ($projectId) {
            $query->where('project_id', $projectId);
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'project_id' => ['required', 'exists:projects,id'],
            'label'      => ['required', 'string', 'max:120'],
            'amount'     => ['required', 'numeric', 'min:0'],
            'currency'   => ['nullable', 'string', 'size:3'],
            'due_date'   => ['nullable', 'date'],
            'notes'      => ['nullable', 'string'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        // New rows default to the end of the project's ledger.
        if (! isset($data['sort_order'])) {
            $data['sort_order'] = (int) Payment::where('project_id', $data['project_id'])->max('sort_order') + 1;
        }

        $payment = Payment::create($data);

        ActivityLogger::log('payment.create', $payment, [
            'amount'   => ['old' => null, 'new' => (float) $payment->amount],
            'currency' => ['old' => null, 'new' => $payment->currency],
            'label'    => ['old' => null, 'new' => $payment->label],
        ], $payment->project->name . ' — ' . $payment->label);

        return response()->json($payment->load(['receivedBy:id,name', 'project:id,name']), 201);
    }

    public function update(Request $request, Payment $payment): JsonResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'label'       => ['sometimes', 'string', 'max:120'],
            'amount'      => ['sometimes', 'numeric', 'min:0'],
            'currency'    => ['sometimes', 'string', 'size:3'],
            'due_date'    => ['sometimes', 'nullable', 'date'],
            'received_at' => ['sometimes', 'nullable', 'date'],
            'notes'       => ['sometimes', 'nullable', 'string'],
            'sort_order'  => ['sometimes', 'integer'],
        ]);

        // received_at and the audit user move together. Clearing received_at
        // also clears the user; setting it (without an explicit audit) stamps
        // the current user.
        if (array_key_exists('received_at', $data)) {
            if ($data['received_at'] === null) {
                $data['received_by_user_id'] = null;
            } elseif ($payment->received_at === null) {
                $data['received_by_user_id'] = Auth::id();
            }
        }

        // Snapshot pre-update so the audit log can record the diff. Limited
        // to fields the form actually exposes — internal columns like
        // updated_at would create noise.
        $before = $payment->only(['amount', 'currency', 'label', 'received_at', 'due_date', 'notes']);
        $payment->update($data);
        $after  = $payment->fresh()->only(['amount', 'currency', 'label', 'received_at', 'due_date', 'notes']);
        $diff   = ActivityLogger::diff($before, $after);
        if (! empty($diff)) {
            ActivityLogger::log('payment.update', $payment, $diff,
                $payment->project->name . ' — ' . $payment->label);
        }

        return response()->json($payment->fresh()->load(['receivedBy:id,name', 'project:id,name']));
    }

    public function destroy(Payment $payment): JsonResponse
    {
        $this->authorizeManage();

        // Capture label/amount BEFORE the cascade — once delete() fires the
        // row is gone and we can't reach project->name through it anymore.
        $label = $payment->project?->name . ' — ' . $payment->label;
        ActivityLogger::log('payment.delete', $payment, [
            'amount' => ['old' => (float) $payment->amount, 'new' => null],
        ], $label);

        $payment->delete();
        return response()->json(['ok' => true]);
    }

    /**
     * One-click "mark this instalment as received now" shortcut. Stamps
     * received_at = now() and received_by_user_id = current user. Idempotent:
     * already-received rows return unchanged.
     */
    public function markReceived(Payment $payment): JsonResponse
    {
        $this->authorizeManage();

        if ($payment->received_at === null) {
            $payment->update([
                'received_at'         => now(),
                'received_by_user_id' => Auth::id(),
            ]);

            ActivityLogger::log('payment.mark_received', $payment, [
                'received_at' => ['old' => null, 'new' => $payment->received_at?->toIso8601String()],
            ], $payment->project?->name . ' — ' . $payment->label);
        }

        return response()->json($payment->fresh()->load(['receivedBy:id,name', 'project:id,name']));
    }
}
