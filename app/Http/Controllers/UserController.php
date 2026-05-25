<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ActivityLogger;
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

        ActivityLogger::log('user.create', $user, [
            'name'  => ['old' => null, 'new' => $user->name],
            'email' => ['old' => null, 'new' => $user->email],
            'roles' => ['old' => null, 'new' => $user->roleList()],
        ], $user->name);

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

        // Last-admin guard. Blocking or demoting the only remaining active
        // admin would lock everyone out of user management. Self-deletion
        // is already blocked above; this protects the cross-user path
        // (admin A blocks/demotes admin B, leaving zero admins). We count
        // "active" = admin role + not currently blocked, on either primary
        // OR secondary roles.
        $wouldRemoveAdmin = ($user->hasRole('admin')) && (
            (array_key_exists('roles', $data) && ! in_array('admin', $data['roles'], true))
            || (array_key_exists('is_blocked', $data) && $data['is_blocked'])
        );
        if ($wouldRemoveAdmin) {
            $activeAdminsExcludingTarget = User::query()
                ->where('id', '!=', $user->id)
                ->where('is_blocked', false)
                ->where(function ($q) {
                    $q->where('role', 'admin')
                      ->orWhereHas('secondaryRoles', fn ($r) => $r->where('role', 'admin'));
                })
                ->count();
            if ($activeAdminsExcludingTarget === 0) {
                return response()->json([
                    'message' => "Can't block or demote the last active admin — at least one unblocked admin must remain.",
                ], 422);
            }
        }

        // Snapshot before the writes — used by the audit log below to
        // record what actually changed about this user.
        $beforeRoles    = $user->roleList();
        $beforeBlocked  = (bool) $user->is_blocked;
        $beforeName     = $user->name;
        $beforeEmail    = $user->email;

        if (array_key_exists('roles', $data)) {
            $user->syncRoleList($data['roles']);
            unset($data['roles']);
        }

        if (! empty($data)) {
            $user->update($data);
        }

        $user->load('secondaryRoles');

        // Audit anything that meaningfully changed about this user.
        $diff = [];
        if ($user->name  !== $beforeName)  $diff['name']  = ['old' => $beforeName,  'new' => $user->name];
        if ($user->email !== $beforeEmail) $diff['email'] = ['old' => $beforeEmail, 'new' => $user->email];
        if ((bool) $user->is_blocked !== $beforeBlocked) {
            $diff['is_blocked'] = ['old' => $beforeBlocked, 'new' => (bool) $user->is_blocked];
        }
        $afterRoles = $user->roleList();
        if ($beforeRoles !== $afterRoles) {
            $diff['roles'] = ['old' => $beforeRoles, 'new' => $afterRoles];
        }
        if (! empty($diff)) {
            ActivityLogger::log('user.update', $user, $diff, $user->name);
        }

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

        // Tell the user their password just got reset so an unauthorised
        // change doesn't sit silent. We deliberately don't ship the new
        // password — that'd defeat the point — just "by who, when".
        if ($user->id !== Auth::id()) {
            $admin = Auth::user();
            $user->notify(new \App\Notifications\PasswordResetByAdminNotification($admin));
        }

        // Audit trail: record the event but NEVER the password value.
        ActivityLogger::log('user.password_reset', $user, null, $user->name);

        return response()->json(['ok' => true, 'message' => 'Password updated.']);
    }

    public function destroy(User $user): JsonResponse
    {
        $this->authorizeAdmin();

        if ($user->id === Auth::id()) {
            return response()->json(['message' => "You can't delete your own account."], 422);
        }

        // Capture orphan counts BEFORE the cascade (workflow_tasks.assigned_to
        // and subtasks.assigned_to are nullOnDelete — after delete() the rows
        // still exist but lose their assignee, so we'd lose the count).
        $orphanTasks    = \App\Models\WorkflowTask::where('assigned_to', $user->id)->count();
        $orphanSubtasks = \App\Models\Subtask::where('assigned_to', $user->id)->count();
        $deletedName    = $user->name;

        // Audit BEFORE the delete so we have the subject's id/label.
        ActivityLogger::log('user.delete', $user, null, $deletedName, [
            'orphan_tasks'    => $orphanTasks,
            'orphan_subtasks' => $orphanSubtasks,
        ]);

        $user->delete();

        // Tell the other admins/PMs which queues just emptied so they can
        // reassign work before engineers stop seeing tasks they had open.
        // Excludes the actor themselves — they obviously already know.
        $actor = Auth::user();
        if ($orphanTasks > 0 || $orphanSubtasks > 0) {
            $reviewers = User::query()
                ->where('id', '!=', $actor?->id)
                ->where(function ($q) {
                    $q->whereIn('role', ['admin', 'pm'])
                      ->orWhereHas('secondaryRoles', fn ($r) => $r->whereIn('role', ['admin', 'pm']));
                })
                ->get();
            if ($reviewers->isNotEmpty()) {
                \Illuminate\Support\Facades\Notification::send(
                    $reviewers,
                    new \App\Notifications\UserDeletedNotification(
                        $deletedName,
                        $actor?->name,
                        $orphanTasks,
                        $orphanSubtasks,
                    )
                );
            }
        }

        return response()->json(null, 204);
    }

    private function authorizeAdmin(): void
    {
        if (! Auth::user()?->hasRole('admin')) {
            abort(403, 'Only admins can manage users.');
        }
    }
}
