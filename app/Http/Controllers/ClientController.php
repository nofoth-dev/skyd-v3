<?php

namespace App\Http\Controllers;

use App\Models\client;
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

    public function index(): JsonResponse
    {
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
            'address'  => ['nullable', 'string', 'max:255'],
            'priority' => ['sometimes', Rule::in(['standard', 'priority', 'critical'])],
        ]);

        return response()->json(client::create($data), 201);
    }

    public function show(client $client): JsonResponse
    {
        return response()->json($client->load('projects'));
    }

    public function update(Request $request, client $client): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'     => ['sometimes', 'string', 'max:255'],
            'email'    => ['nullable', 'email', 'max:255'],
            'phone'    => ['nullable', 'string', 'max:50'],
            'address'  => ['nullable', 'string', 'max:255'],
            'priority' => ['sometimes', Rule::in(['standard', 'priority', 'critical'])],
        ]);

        // When the client's priority shifts (e.g. standard → critical), cascade
        // it to every project under this client and rebuild their task hours +
        // schedules. Without this, FactorCalculator would still read the stale
        // project-level priority and column P/Q wouldn't move.
        $priorityChanged = array_key_exists('priority', $data)
            && $data['priority'] !== $client->priority;

        DB::transaction(function () use ($client, $data, $priorityChanged) {
            $client->update($data);

            if (! $priorityChanged) {
                return;
            }

            $client->load('projects.workflow.tasks.tsr');
            foreach ($client->projects as $project) {
                $project->update(['priority' => $data['priority']]);
                $project->recomputeAfterFactorChange(['priority']);
            }
        });

        return response()->json($client->fresh());
    }

    public function destroy(client $client): JsonResponse
    {
        $this->authorizeManager();

        $client->delete();

        return response()->json(null, 204);
    }
}
