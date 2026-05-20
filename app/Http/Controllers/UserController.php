<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(): JsonResponse
    {
        $this->authorizeAdmin();
        return response()->json(
            User::with('secondaryRoles')->withCount('assignedTasks')->orderBy('name')->get()->map(fn ($u) => [
                'id'                   => $u->id,
                'name'                 => $u->name,
                'email'                => $u->email,
                'role'                 => $u->role,
                'roles'                => $u->roleList(),
                'is_blocked'           => (bool) $u->is_blocked,
                'assigned_tasks_count' => $u->assigned_tasks_count,
                'created_at'           => $u->created_at?->toIso8601String(),
            ])
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $data = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'email', 'max:255', 'unique:users,email'],
            'role'     => ['sometimes', Rule::in(User::ROLES)],
            'roles'    => ['sometimes', 'array', 'min:1'],
            'roles.*'  => [Rule::in(User::ROLES)],
            'password' => ['required', 'string', 'min:6'],
        ]);

        // Use roles[] if provided, otherwise fall back to single role, otherwise default.
        $roles = $data['roles'] ?? (isset($data['role']) ? [$data['role']] : ['engineer']);
        unset($data['roles'], $data['role']);

        $data['role'] = $roles[0]; // satisfy the NOT-NULL primary column up front
        $user = User::create($data);
        $user->syncRoleList($roles);

        return response()->json([
            'id'         => $user->id,
            'name'       => $user->name,
            'email'      => $user->email,
            'role'       => $user->role,
            'roles'      => $user->refresh()->roleList(),
            'is_blocked' => (bool) $user->is_blocked,
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->authorizeAdmin();

        $data = $request->validate([
            'name'       => ['sometimes', 'string', 'max:255'],
            'email'      => ['sometimes', 'email', 'max:255', Rule::unique('users','email')->ignore($user->id)],
            'roles'      => ['sometimes', 'array', 'min:1'],
            'roles.*'    => [Rule::in(User::ROLES)],
            'is_blocked' => ['sometimes', 'boolean'],
        ]);

        // Prevent admins from blocking themselves or stripping their own admin role.
        if ($user->id === Auth::id()) {
            if (array_key_exists('is_blocked', $data) && $data['is_blocked']) {
                return response()->json(['message' => "You can't block your own account."], 422);
            }
            if (array_key_exists('roles', $data) && ! in_array('admin', $data['roles'], true)) {
                return response()->json(['message' => "You can't remove your own admin role."], 422);
            }
        }

        if (array_key_exists('roles', $data)) {
            $user->syncRoleList($data['roles']);
            unset($data['roles']);
        }

        if (! empty($data)) {
            $user->update($data);
        }

        $user->load('secondaryRoles');

        return response()->json([
            'id'         => $user->id,
            'name'       => $user->name,
            'email'      => $user->email,
            'role'       => $user->role,
            'roles'      => $user->roleList(),
            'is_blocked' => (bool) $user->is_blocked,
        ]);
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $this->authorizeAdmin();

        $data = $request->validate([
            'password' => ['required', 'string', 'min:6'],
        ]);

        $user->update(['password' => $data['password']]);

        return response()->json(['ok' => true, 'message' => 'Password updated.']);
    }

    public function destroy(User $user): JsonResponse
    {
        $this->authorizeAdmin();

        if ($user->id === Auth::id()) {
            return response()->json(['message' => "You can't delete your own account."], 422);
        }

        $user->delete();

        return response()->json(null, 204);
    }

    private function authorizeAdmin(): void
    {
        if (! Auth::user()?->hasRole('admin')) {
            abort(403, 'Only admins can manage users.');
        }
    }
}
