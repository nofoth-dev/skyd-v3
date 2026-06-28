<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Project;
use App\Services\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
            'project_id'       => ['required', 'exists:projects,id'],
            'label'            => ['required', 'string', 'max:120'],
            'amount'           => ['required', 'numeric', 'min:0'],
            'received_amount'  => ['nullable', 'numeric', 'min:0'],
            'currency'         => ['nullable', 'string', 'size:3'],
            'payment_method'   => ['nullable', Rule::in(['cash', 'bank', 'cheque', 'card', 'other'])],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'receipt_number'   => ['nullable', 'string', 'max:80'],
            'vat_rate'         => ['nullable', 'numeric', 'min:0', 'max:100'],
            'due_date'         => ['nullable', 'date'],
            'notes'            => ['nullable', 'string'],
            'sort_order'       => ['nullable', 'integer'],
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
            'label'            => ['sometimes', 'string', 'max:120'],
            'amount'           => ['sometimes', 'numeric', 'min:0'],
            'received_amount'  => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency'         => ['sometimes', 'string', 'size:3'],
            'payment_method'   => ['sometimes', 'nullable', Rule::in(['cash', 'bank', 'cheque', 'card', 'other'])],
            'reference_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'receipt_number'   => ['sometimes', 'nullable', 'string', 'max:80'],
            'vat_rate'         => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'due_date'         => ['sometimes', 'nullable', 'date'],
            'received_at'      => ['sometimes', 'nullable', 'date'],
            'notes'            => ['sometimes', 'nullable', 'string'],
            'sort_order'       => ['sometimes', 'integer'],
        ]);

        // Phase 5 — frozen after receipt. Once `received_at` is stamped,
        // the money-bearing fields can't be edited directly: the accountant
        // has to file an adjustment row (refund / discount / write_off) so
        // the original receipt stays auditable. Sort order, notes, and
        // unchecking received_at are still allowed.
        $frozenFields = ['amount', 'received_amount', 'vat_rate', 'currency',
                         'payment_method', 'reference_number', 'receipt_number'];
        if ($payment->received_at !== null) {
            // Money fields use decimal:2 casts, so 100 (sent) stringifies to
            // "100" while the stored value stringifies to "100.00". Compare
            // those as normalised numbers to avoid a false-positive freeze on
            // an unchanged round-trip; textual fields stay string-compared.
            $numericFrozen = ['amount', 'received_amount', 'vat_rate'];
            $attemptingFrozenEdit = array_intersect($frozenFields, array_keys($data));
            // Allow no-op writes (same value as currently stored) — the JS
            // sometimes round-trips a field unchanged after another save.
            $actualChanges = collect($attemptingFrozenEdit)
                ->filter(function ($f) use ($data, $payment, $numericFrozen) {
                    if (in_array($f, $numericFrozen, true)) {
                        return number_format((float) $data[$f], 2, '.', '')
                            !== number_format((float) $payment->{$f}, 2, '.', '');
                    }
                    return (string) $data[$f] !== (string) $payment->{$f};
                })
                ->all();
            if (! empty($actualChanges)) {
                return response()->json([
                    'message' => 'This payment is received and frozen. File an adjustment (refund / discount / write_off) instead of editing the original.',
                    'frozen_fields' => array_values($actualChanges),
                ], 422);
            }
        }

        // Stamp who edited last for in-row audit visibility (the activity
        // log captures the diff separately below).
        if (! empty($data)) {
            $data['last_edited_by_user_id'] = Auth::id();
        }

        // Fields the audit diff covers. Limited to what the form exposes —
        // internal columns like updated_at would create noise.
        $auditedFields = [
            'amount', 'received_amount', 'currency', 'payment_method',
            'reference_number', 'receipt_number', 'vat_rate',
            'label', 'received_at', 'due_date', 'notes',
        ];

        // Lock + re-read inside a transaction so the null->received transition
        // is decided under the lock — a concurrent double-receive can't both
        // see received_at === null and double-fire the milestone auto-close
        // cascade. received_by stamping mirrors the locked state.
        $diff = DB::transaction(function () use ($payment, $data, $auditedFields) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();

            // received_at and the audit user move together. Clearing
            // received_at also clears the user; setting it (without an
            // explicit audit) stamps the current user — decided under lock.
            if (array_key_exists('received_at', $data)) {
                if ($data['received_at'] === null) {
                    $data['received_by_user_id'] = null;
                } elseif ($locked->received_at === null) {
                    $data['received_by_user_id'] = Auth::id();
                }
            }

            $before = $locked->only($auditedFields);
            $locked->update($data);
            $after  = $locked->fresh()->only($auditedFields);

            return ActivityLogger::diff($before, $after);
        });

        if (! empty($diff)) {
            ActivityLogger::log('payment.update', $payment, $diff,
                $payment->project->name . ' — ' . $payment->label);
        }

        return response()->json($payment->fresh()->load(['receivedBy:id,name', 'project:id,name']));
    }

    public function destroy(Payment $payment): JsonResponse
    {
        $this->authorizeManage();

        // A received instalment is frozen — deleting it would erase a settled
        // receipt. Reverse it with an adjustment (refund) instead.
        if ($payment->received_at !== null) {
            return response()->json([
                'message' => 'This payment is received and frozen. File a refund adjustment to reverse it — received instalments can\'t be deleted.',
            ], 422);
        }

        // Refuse if any adjustment exists: payment_adjustments cascadeOnDelete
        // would wipe the append-only refund / discount / write_off audit trail.
        if ($payment->adjustments()->exists()) {
            return response()->json([
                'message' => 'This payment has adjustments on record and can\'t be deleted — the correction trail is append-only.',
            ], 422);
        }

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

        // Lock the row and re-read inside a transaction so a concurrent
        // double-receive can't both pass the null check and double-fire the
        // milestone auto-close cascade + duplicate audit rows. Mirrors
        // TaskCaseRequest::approve. Idempotent for the already-received case.
        DB::transaction(function () use ($payment) {
            $fresh = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->received_at !== null) {
                return;
            }

            $fresh->update([
                'received_at'         => now(),
                'received_by_user_id' => Auth::id(),
                // Default to "full amount received" when marking via the
                // quick button. Partial receipts go through the form
                // where the accountant types received_amount explicitly.
                'received_amount'     => $fresh->received_amount ?? $fresh->amount,
            ]);

            ActivityLogger::log('payment.mark_received', $fresh, [
                'received_at' => ['old' => null, 'new' => $fresh->received_at?->toIso8601String()],
            ], $fresh->project?->name . ' — ' . $fresh->label);
        });

        return response()->json($payment->fresh()->load(['receivedBy:id,name', 'project:id,name']));
    }

    /**
     * Phase 4 — file an adjustment on top of a (frozen) payment row.
     * Refunds, post-receipt discounts, write-offs all land here so the
     * original receipt stays intact. Project::paymentTotals folds these
     * into billed/received automatically.
     */
    public function storeAdjustment(Request $request, Payment $payment): JsonResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'type'   => ['required', Rule::in(['refund', 'discount', 'write_off'])],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $data['payment_id']         = $payment->id;
        $data['created_by_user_id'] = Auth::id();

        $adjustment = \App\Models\PaymentAdjustment::create($data);

        ActivityLogger::log('payment.adjustment', $payment, [
            'type'   => ['old' => null, 'new' => $adjustment->type],
            'amount' => ['old' => null, 'new' => (float) $adjustment->amount],
        ], $payment->project?->name . ' — ' . $payment->label . ' · ' . $adjustment->type);

        return response()->json($adjustment->load('createdBy:id,name'), 201);
    }

    /**
     * Phase 3 UI — return the activity-log timeline for a single payment.
     * Read-only; admin/PM/accountant can view, mutation paths still gated.
     * Used by the history pane in the payment row's expanded detail.
     */
    public function history(Payment $payment): JsonResponse
    {
        $this->authorizeView();

        $entries = \Illuminate\Support\Facades\DB::table('activity_logs')
            ->where('subject_type', Payment::class)
            ->where('subject_id', $payment->id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get(['id', 'actor_name', 'action', 'changes', 'created_at']);

        return response()->json($entries->map(fn ($e) => [
            'id'         => $e->id,
            'actor'      => $e->actor_name,
            'action'     => $e->action,
            'changes'    => $e->changes ? json_decode($e->changes, true) : null,
            'created_at' => $e->created_at,
        ]));
    }

    public function destroyAdjustment(\App\Models\PaymentAdjustment $adjustment): JsonResponse
    {
        $this->authorizeManage();

        $payment = $adjustment->payment;
        ActivityLogger::log('payment.adjustment_delete', $payment, [
            'type'   => ['old' => $adjustment->type,   'new' => null],
            'amount' => ['old' => (float) $adjustment->amount, 'new' => null],
        ], $payment?->project?->name . ' — ' . $payment?->label);

        $adjustment->delete();
        return response()->json(['ok' => true]);
    }
}
