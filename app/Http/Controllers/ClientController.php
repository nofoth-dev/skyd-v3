<?php

namespace App\Http\Controllers;

use App\Models\client;
use App\Models\Payment;
use App\Models\PaymentAdjustment;
use App\Models\Project;
use App\Models\WorkflowTemplate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ClientController extends Controller
{
    private function authorizeManager(): void
    {
        if (! Auth::user()?->hasRole('admin', 'pm')) {
            throw new AuthorizationException('Only admin or PM can manage clients.');
        }
    }

    /**
     * Reading the client roster is OK for anyone who can manage projects
     * (BD picks who to pitch, accountant cross-references invoices).
     * Engineers/freelancers see clients only through the project shell
     * they're working on, not the raw roster.
     */
    private function authorizeReader(): void
    {
        $u = Auth::user();
        if (! $u?->hasRole('admin', 'pm', 'business developer', 'accountant')) {
            throw new AuthorizationException('Only admin, PM, BD or accountant can list clients.');
        }
    }

    public function index(): JsonResponse
    {
        $this->authorizeReader();
        return response()->json(
            client::withCount('projects')->latest()->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['nullable', 'email', 'max:255'],
            'phone'    => ['nullable', 'string', 'max:50'],
            'status'   => ['sometimes', Rule::in(['client', 'prospect'])],
        ]);

        return response()->json(client::create($data), 201);
    }

    public function show(client $client): JsonResponse
    {
        $this->authorizeReader();
        return response()->json($client->load('projects'));
    }

    public function update(Request $request, client $client): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'     => ['sometimes', 'string', 'max:255'],
            'email'    => ['nullable', 'email', 'max:255'],
            'phone'    => ['nullable', 'string', 'max:50'],
            'status'   => ['sometimes', Rule::in(['client', 'prospect'])],
        ]);

        // Priority now lives on the project (one client can run projects at
        // different urgencies), so there's no client-level priority cascade
        // here anymore — managers set priority per project on /projects-page.
        $client->update($data);

        return response()->json($client->fresh());
    }

    /**
     * Convert a prospect into a real client: create their first project from a
     * chosen workflow template (e.g. Gold), materialise + start its workflow,
     * and flip status to `client` — all in one transaction so a failed template
     * application never leaves a half-converted prospect.
     */
    public function convert(Request $request, client $client): JsonResponse
    {
        $this->authorizeManager();

        if (! $client->isProspect()) {
            return response()->json(['message' => 'This client is already converted.'], 422);
        }

        $data = $request->validate([
            'template_id'    => ['required', 'exists:workflow_templates,id'],
            'project_name'   => ['nullable', 'string', 'max:255'],
            'lod'            => ['sometimes', Rule::in(['200', '300', '400'])],
            'area'           => ['sometimes', 'integer', function ($attribute, $value, $fail) {
                // Same sentinel as ProjectController: -1 = "doesn't apply", else
                // a positive m² figure. Without this a convert could seed area=0.
                if ((int) $value !== -1 && (int) $value < 1) {
                    $fail('Area must be at least 1 m² (or -1 to mark as not applicable).');
                }
            }],
            'priority'       => ['sometimes', Rule::in(['standard', 'priority', 'critical'])],
            'address'        => ['nullable', 'string', 'max:255'],
            'contract_value' => ['nullable', 'numeric', 'min:0'],
            'start_date'     => ['nullable', 'date'],
        ]);

        $project = DB::transaction(function () use ($client, $data) {
            $project = Project::create([
                'client_id'      => $client->id,
                'name'           => $data['project_name'] ?? ($client->name . ' — Project'),
                'lod'            => $data['lod'] ?? '300',
                'area'           => $data['area'] ?? 400,
                'priority'       => $data['priority'] ?? 'standard',
                'address'        => $data['address'] ?? null,
                'contract_value' => $data['contract_value'] ?? null,
                // Setting a start_date here auto-starts the project's first task;
                // leaving it null materialises the workflow LOCKED until one is set.
                'start_date'     => $data['start_date'] ?? null,
            ]);
            WorkflowTemplate::findOrFail($data['template_id'])->applyToProject($project);
            // No start_date → workflow pending + project snapped to 'hold';
            // restore to in_progress (it opens when a start_date lands).
            $project->refresh();
            if ($project->status === 'hold') {
                $project->update(['status' => 'in_progress']);
            }
            $client->update(['status' => 'client']);

            return $project;
        });

        return response()->json([
            'client'  => $client->fresh(),
            'project' => $project->refresh()->load(['client', 'workflow.tasks']),
        ], 201);
    }

    public function destroy(client $client): JsonResponse
    {
        $this->authorizeManager();

        // Deleting a client cascades projects → payments → payment_adjustments
        // (all cascadeOnDelete), which would permanently destroy received money
        // receipts and the append-only adjustment trail. Refuse the delete if any
        // of the client's projects carries real money history.
        $projectIds = $client->projects()->pluck('id');

        $hasReceived = Payment::whereIn('project_id', $projectIds)
            ->whereNotNull('received_at')
            ->exists();
        $hasAdjustments = PaymentAdjustment::whereIn(
            'payment_id',
            Payment::whereIn('project_id', $projectIds)->select('id')
        )->exists();

        if ($hasReceived || $hasAdjustments) {
            return response()->json([
                'message' => 'Cannot delete this client: one or more of their projects has received payments or payment adjustments. Money history must be preserved.',
            ], 422);
        }

        $client->delete();

        return response()->json(null, 204);
    }
}
