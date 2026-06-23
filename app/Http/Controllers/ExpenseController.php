<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Project;
use App\Services\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Project expense ledger — MVP slice of Phase 8 (Expenses).
 *
 * Money OUT for a specific project: fuel for a site visit, supplier
 * receipt, taxi to a client meeting, etc. Read access is admin + accountant
 * (see User::canViewExpenses); write access is accountant-only.
 *
 * Scoped to a project — all four routes take a {project} param.
 * Firm-wide expenses (rent, payroll) are out of scope for this MVP.
 */
class ExpenseController extends Controller
{
    private function authorizeManage(): void
    {
        if (! Auth::user()?->canManageExpenses()) {
            throw new AuthorizationException('Only the accountant can create or modify expenses.');
        }
    }

    private function authorizeView(): void
    {
        if (! Auth::user()?->canViewExpenses()) {
            throw new AuthorizationException('Only admin or accountant can view expenses.');
        }
    }

    public function index(Project $project): JsonResponse
    {
        $this->authorizeView();

        $rows = $project->expenses()
            ->with('createdBy:id,name')
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();

        return response()->json($rows);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'category'         => ['required', Rule::in(['transport', 'other'])],
            'amount'           => ['required', 'numeric', 'min:0.01'],
            'currency'         => ['nullable', 'string', 'size:3'],
            'paid_at'          => ['required', 'date'],
            'paid_to'          => ['nullable', 'string', 'max:120'],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'notes'            => ['nullable', 'string'],
        ]);

        $data['project_id']         = $project->id;
        $data['created_by_user_id'] = Auth::id();

        $expense = Expense::create($data);

        ActivityLogger::log('expense.create', $expense, [
            'amount'   => ['old' => null, 'new' => (float) $expense->amount],
            'category' => ['old' => null, 'new' => $expense->category],
            'paid_to'  => ['old' => null, 'new' => $expense->paid_to],
        ], $project->name . ' — ' . $expense->category . ' · ' . ($expense->paid_to ?? '—'));

        return response()->json($expense->load('createdBy:id,name'), 201);
    }

    public function update(Request $request, Project $project, Expense $expense): JsonResponse
    {
        $this->authorizeManage();
        $this->ensureBelongs($project, $expense);

        $data = $request->validate([
            'category'         => ['sometimes', Rule::in(['transport', 'other'])],
            'amount'           => ['sometimes', 'numeric', 'min:0.01'],
            'currency'         => ['sometimes', 'nullable', 'string', 'size:3'],
            'paid_at'          => ['sometimes', 'date'],
            'paid_to'          => ['sometimes', 'nullable', 'string', 'max:120'],
            'reference_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'notes'            => ['sometimes', 'nullable', 'string'],
        ]);

        $audited = ['category', 'amount', 'paid_at', 'paid_to', 'reference_number', 'notes'];
        $before  = $expense->only($audited);
        $expense->update($data);
        $after   = $expense->fresh()->only($audited);
        $diff    = ActivityLogger::diff($before, $after);
        if (! empty($diff)) {
            ActivityLogger::log('expense.update', $expense, $diff,
                $project->name . ' — ' . $expense->category);
        }

        return response()->json($expense->fresh()->load('createdBy:id,name'));
    }

    public function destroy(Project $project, Expense $expense): JsonResponse
    {
        $this->authorizeManage();
        $this->ensureBelongs($project, $expense);

        ActivityLogger::log('expense.delete', $expense, [
            'amount' => ['old' => (float) $expense->amount, 'new' => null],
        ], $project->name . ' — ' . $expense->category);

        $expense->delete();
        return response()->json(['ok' => true]);
    }

    /**
     * Guard against /projects/X/expenses/Y where Y belongs to a different
     * project. Without this the route binding would happily serve the row.
     */
    private function ensureBelongs(Project $project, Expense $expense): void
    {
        if ($expense->project_id !== $project->id) {
            abort(404);
        }
    }
}
