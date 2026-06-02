<?php

namespace App\Http\Controllers;

use App\Models\client;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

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
        ]);

        // Priority now lives on the project (one client can run projects at
        // different urgencies), so there's no client-level priority cascade
        // here anymore — managers set priority per project on /projects-page.
        $client->update($data);

        return response()->json($client->fresh());
    }

    public function destroy(client $client): JsonResponse
    {
        $this->authorizeManager();

        $client->delete();

        return response()->json(null, 204);
    }
}
