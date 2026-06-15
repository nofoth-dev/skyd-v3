@php
    use App\Models\User;

    abort_unless(auth()->user()?->hasRole('admin'), 403);

    $rows = User::with('secondaryRoles')->withCount('assignedTasks')->orderBy('name')->get()->map(fn ($u) => [
        'id'                   => (string) $u->id,
        'name'                 => $u->name,
        'email'                => $u->email,
        'role'                 => $u->role,
        'roles'                => $u->roleList(),
        'is_blocked'           => (bool) $u->is_blocked,
        'assigned_tasks_count' => $u->assigned_tasks_count,
        'created_at'           => optional($u->created_at)?->format('Y-m-d'),
    ]);

    $roles = User::ROLES;
@endphp

<x-layout heading="Employees" subheading="{{ $rows->count() }} accounts · admin-only · create, edit, block, reset password">

    <div x-data="employeesPage({{ Js::from($rows) }}, {{ Js::from($roles) }})" class="space-y-5">

        <x-page-hero
            eyebrow="Admin"
            title='Manage your <span class="text-gradient">team</span>.'
            subtitle="Create accounts, change roles, block users who left, reset forgotten passwords."
            tone="indigo">
            <button @click="adding = true"
                    class="inline-flex items-center gap-1.5 text-sm font-semibold rounded-xl bg-white text-slate-900 hover:scale-[1.03] transition px-4 py-2 shadow-lg">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m-8-8h16"/></svg>
                New employee
            </button>
        </x-page-hero>

        {{-- ============ Add modal ============ --}}
        <div x-show="adding" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div @click.outside="cancelAdd()"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 scale-95"
                 x-transition:enter-end="opacity-100 scale-100"
                 class="bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                    <h3 class="text-base font-semibold">New employee</h3>
                    <button @click="cancelAdd()" class="text-slate-400 hover:text-slate-700 p-1">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                <div class="p-5 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">Name <span class="text-rose-500">*</span></label>
                        <input x-model="draft.name" placeholder="Full name"
                               class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">Email <span class="text-rose-500">*</span></label>
                        <input type="email" x-model="draft.email" placeholder="name@company.com"
                               class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1.5">Roles <span class="text-rose-500">*</span> <span class="text-slate-400 font-normal">— one or more</span></label>
                        <div class="flex flex-wrap items-center gap-1.5 border border-slate-300 rounded-lg px-2 py-2 min-h-[42px]">
                            <template x-for="r in draft.roles" :key="r">
                                <span :class="roleTone(r)"
                                      class="inline-flex items-center gap-1 text-[11px] font-medium pl-2 pr-1 py-0.5 rounded-full ring-1">
                                    <span x-text="r"></span>
                                    <button @click="draft.roles = draft.roles.filter(x => x !== r)"
                                            class="opacity-60 hover:opacity-100 hover:text-rose-700 transition" title="Remove">
                                        <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>
                                </span>
                            </template>
                            <div class="relative" x-data="{ open: false }">
                                <button @click="open = !open"
                                        @click.outside="open = false"
                                        type="button"
                                        class="text-[11px] font-medium px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 hover:bg-slate-200 transition">
                                    + add
                                </button>
                                <div x-show="open" x-cloak x-transition
                                     class="absolute z-20 left-0 top-full mt-1 w-44 bg-white border border-slate-200 rounded-xl shadow-lg overflow-hidden">
                                    <template x-for="r in roles.filter(x => !draft.roles.includes(x))" :key="r">
                                        <button @click="draft.roles.push(r); open = false" type="button"
                                                class="block w-full text-left text-xs px-3 py-1.5 hover:bg-slate-50 capitalize"
                                                x-text="r"></button>
                                    </template>
                                    <template x-if="roles.every(x => draft.roles.includes(x))">
                                        <div class="text-[10px] text-slate-400 px-3 py-2">All roles already selected</div>
                                    </template>
                                </div>
                            </div>
                        </div>
                        <p class="text-[10px] text-slate-400 mt-1">First role becomes the user's primary role (used for display).</p>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">Password <span class="text-rose-500">*</span></label>
                        <input type="text" x-model="draft.password" placeholder="min 6 chars"
                               class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                    </div>
                    <div x-show="error" x-text="error" class="text-xs text-rose-600 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2"></div>
                </div>
                <div class="px-5 py-4 border-t border-slate-100 bg-slate-50/50 flex justify-end gap-2">
                    <button @click="cancelAdd()" class="text-sm text-slate-600 hover:text-slate-900 px-4 py-2">Cancel</button>
                    <button @click="create()" :disabled="!draft.name || !draft.email || !draft.password || draft.password.length < 6 || draft.roles.length === 0 || saving"
                            class="text-sm font-semibold text-white bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500 disabled:opacity-50 hover:scale-[1.02] disabled:hover:scale-100 rounded-xl px-4 py-2 shadow-md transition">
                        <span x-show="!saving">Create employee</span>
                        <span x-show="saving" x-cloak>Creating…</span>
                    </button>
                </div>
            </div>
        </div>

        {{-- ============ Password reset modal ============ --}}
        <div x-show="pwOpen" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div @click.outside="closePw()"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 scale-95"
                 x-transition:enter-end="opacity-100 scale-100"
                 class="bg-white rounded-2xl shadow-2xl w-full max-w-sm overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold">Reset password</h3>
                        <p class="text-xs text-slate-500" x-text="pwTarget?.name"></p>
                    </div>
                    <button @click="closePw()" class="text-slate-400 hover:text-slate-700 p-1">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                <div class="p-5">
                    <label class="block text-xs font-medium text-slate-600 mb-1.5">New password <span class="text-rose-500">*</span></label>
                    <input type="text" x-model="pwNew" placeholder="min 6 chars"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                    <p class="text-[11px] text-slate-500 mt-2">The user will sign in with this password next time.</p>
                    <div x-show="pwError" x-text="pwError" class="mt-2 text-xs text-rose-600"></div>
                </div>
                <div class="px-5 py-3 border-t border-slate-100 bg-slate-50/50 flex justify-end gap-2">
                    <button @click="closePw()" class="text-sm text-slate-600 hover:text-slate-900 px-3 py-1.5">Cancel</button>
                    <button @click="resetPassword()" :disabled="!pwNew || pwNew.length < 6"
                            class="text-sm font-semibold text-white bg-gradient-to-r from-emerald-500 to-teal-500 disabled:opacity-50 hover:scale-[1.02] rounded-xl px-3 py-1.5 shadow transition">
                        Save password
                    </button>
                </div>
            </div>
        </div>

        {{-- ============ Employees grid ============ --}}
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden lift-in lift-in-2">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-4 py-3 text-left">Employee</th>
                        <th class="px-4 py-3 text-left">Email</th>
                        <th class="px-4 py-3 text-left">Role</th>
                        <th class="px-4 py-3 text-right">Tasks</th>
                        <th class="px-4 py-3 text-left">Status</th>
                        <th class="px-4 py-3 w-44"></th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="row in rows" :key="row.id">
                        <tr class="border-t border-slate-100 hover:bg-slate-50/60"
                            :class="{ 'opacity-60': row._saving, 'bg-rose-50/30': row.is_blocked }">
                            <td class="px-4 py-2.5">
                                <div class="flex items-center gap-3">
                                    <div class="h-9 w-9 shrink-0 rounded-full bg-linear-to-br from-indigo-400 via-violet-500 to-fuchsia-500 text-white flex items-center justify-center text-sm font-semibold">
                                        <span x-text="row.name.charAt(0).toUpperCase()"></span>
                                    </div>
                                    <input class="bg-slate-50/60 border border-transparent hover:border-slate-300 hover:bg-white px-2 py-1 rounded-lg font-medium focus:bg-white focus:border-indigo-400 focus:ring-1 focus:ring-indigo-400 focus:outline-none transition w-full"
                                           x-model="row.name" @change="save(row, 'name')"
                                           title="Editable — click to change the employee's name">
                                </div>
                            </td>
                            <td class="px-4 py-2.5">
                                <input type="email"
                                       class="bg-slate-50/60 border border-transparent hover:border-slate-300 hover:bg-white px-2 py-1 rounded-lg w-full text-slate-700 focus:bg-white focus:border-indigo-400 focus:ring-1 focus:ring-indigo-400 focus:outline-none transition"
                                       x-model="row.email" @change="save(row, 'email')"
                                       title="Editable — click to change the employee's login email">
                            </td>
                            <td class="px-4 py-2.5">
                                <div class="flex flex-wrap items-center gap-1 max-w-xs">
                                    <template x-for="r in row.roles" :key="r">
                                        <span :class="roleTone(r)"
                                              class="inline-flex items-center gap-1 text-[10px] font-medium pl-2 pr-1 py-0.5 rounded-full ring-1">
                                            <span x-text="r"></span>
                                            <button @click="removeRole(row, r)"
                                                    class="opacity-60 hover:opacity-100 hover:text-rose-700 transition"
                                                    title="Remove role">
                                                <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                            </button>
                                        </span>
                                    </template>
                                    {{-- Add-role mini menu. Flips above the
                                         button when there isn't enough room
                                         below — without that, the last row's
                                         dropdown clipped under the table
                                         edge and you couldn't see the
                                         choices. --}}
                                    <div class="relative" x-data="{ open: false, openUp: false }">
                                        <button @click="
                                                    open = !open;
                                                    if (open) {
                                                        const r = $event.currentTarget.getBoundingClientRect();
                                                        // Menu rendered height ≈ 6 roles × 28px + padding ≈ 200px.
                                                        // Flip up when the gap below the button is tighter than that.
                                                        openUp = (window.innerHeight - r.bottom) < 220;
                                                    }
                                                "
                                                @click.outside="open = false"
                                                class="text-[10px] font-medium px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 hover:bg-slate-200 transition">
                                            + add
                                        </button>
                                        <div x-show="open" x-cloak x-transition
                                             :class="openUp ? 'bottom-full mb-1' : 'top-full mt-1'"
                                             class="absolute z-20 left-0 w-44 bg-white border border-slate-200 rounded-xl shadow-lg overflow-hidden">
                                            <template x-for="r in availableRoles(row)" :key="r">
                                                <button @click="addRole(row, r); open = false"
                                                        class="block w-full text-left text-xs px-3 py-1.5 hover:bg-slate-50 capitalize"
                                                        x-text="r"></button>
                                            </template>
                                            <template x-if="availableRoles(row).length === 0">
                                                <div class="text-[10px] text-slate-400 px-3 py-2">All roles already added</div>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums text-slate-500" x-text="row.assigned_tasks_count"></td>
                            <td class="px-4 py-2.5">
                                <button @click="toggleBlock(row)"
                                        :class="row.is_blocked
                                                  ? 'bg-rose-100 text-rose-700 hover:bg-rose-200'
                                                  : 'bg-emerald-100 text-emerald-700 hover:bg-emerald-200'"
                                        class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wide font-medium px-2.5 py-0.5 rounded-full transition">
                                    <span class="h-1.5 w-1.5 rounded-full"
                                          :class="row.is_blocked ? 'bg-rose-500' : 'bg-emerald-500'"></span>
                                    <span x-text="row.is_blocked ? 'blocked' : 'active'"></span>
                                </button>
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                <button @click="openPw(row)"
                                        class="text-xs text-indigo-600 hover:underline mr-3" title="Reset password">
                                    Reset pwd
                                </button>
                                <button @click="remove(row)"
                                        class="text-slate-400 hover:text-rose-600" title="Delete">
                                    <svg class="h-4 w-4 inline" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                </button>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="rows.length === 0">
                        <td colspan="6" class="py-12 text-center text-slate-400">No employees yet.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <script>
    function employeesPage(initialRows, roles) {
        return {
            rows: initialRows.map(r => ({ ...r, _saving: false })),
            roles,

            adding: false,
            saving: false,
            error: '',
            draft: { name: '', email: '', roles: ['engineer'], password: '' },

            pwOpen: false,
            pwTarget: null,
            pwNew: '',
            pwError: '',

            csrf() { return document.querySelector('meta[name=csrf-token]').content; },
            cancelAdd() { this.adding = false; this.draft = { name: '', email: '', roles: ['engineer'], password: '' }; this.error = ''; },

            availableRoles(row) {
                return this.roles.filter(r => !row.roles.includes(r));
            },
            async addRole(row, r) {
                if (row.roles.includes(r)) return;
                const next = [...row.roles, r];
                await this.saveRoles(row, next);
            },
            async removeRole(row, r) {
                if (row.roles.length <= 1) {
                    toast('A user must have at least one role.', "error");
                    return;
                }
                const next = row.roles.filter(x => x !== r);
                await this.saveRoles(row, next);
            },
            async saveRoles(row, nextRoles) {
                row._saving = true;
                try {
                    const res = await fetch(`/users/${row.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ roles: nextRoles }),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || 'save failed');
                    }
                    const fresh = await res.json();
                    row.roles = fresh.roles;
                    row.role  = fresh.role;
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },
            openPw(row) { this.pwTarget = row; this.pwNew = ''; this.pwError = ''; this.pwOpen = true; },
            closePw()   { this.pwOpen = false; this.pwTarget = null; this.pwNew = ''; this.pwError = ''; },

            roleTone(r) {
                return {
                    admin:                 'bg-rose-100  text-rose-700  ring-rose-200',
                    pm:                    'bg-indigo-100 text-indigo-700 ring-indigo-200',
                    engineer:              'bg-sky-100   text-sky-700   ring-sky-200',
                    freelancer:            'bg-violet-100 text-violet-700 ring-violet-200',
                    accountant:            'bg-emerald-100 text-emerald-700 ring-emerald-200',
                    freelancer_lead:       'bg-fuchsia-100 text-fuchsia-700 ring-fuchsia-200',
                    'business developer':  'bg-amber-100 text-amber-700 ring-amber-200',
                }[r] ?? 'bg-slate-100 text-slate-700 ring-slate-200';
            },

            async create() {
                this.error = ''; this.saving = true;
                try {
                    const res = await fetch('/users', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({
                            name:     this.draft.name,
                            email:    this.draft.email,
                            password: this.draft.password,
                            roles:    this.draft.roles,
                        }),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'failed'));
                    }
                    const fresh = await res.json();
                    this.rows.unshift({
                        ...fresh,
                        id: String(fresh.id),
                        roles: fresh.roles ?? [fresh.role],
                        assigned_tasks_count: 0,
                        _saving: false,
                    });
                    this.cancelAdd();
                } catch (e) { this.error = e.message; } finally { this.saving = false; }
            },

            async save(row, field) {
                row._saving = true;
                try {
                    const payload = {}; payload[field] = row[field];
                    const res = await fetch(`/users/${row.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'save failed'));
                    }
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },

            async toggleBlock(row) {
                const next = !row.is_blocked;
                if (next && !await confirmAction({ title: 'Block user', message: `Block ${row.name}? They won't be able to sign in.`, confirmText: 'Block' })) return;
                row.is_blocked = next;
                await this.save(row, 'is_blocked');
            },

            async resetPassword() {
                this.pwError = '';
                if (!this.pwNew || this.pwNew.length < 6) { this.pwError = 'Password must be at least 6 characters.'; return; }
                try {
                    const res = await fetch(`/users/${this.pwTarget.id}/password`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ password: this.pwNew }),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || 'failed');
                    }
                    this.closePw();
                    toast('Password updated.', 'success');
                } catch (e) { this.pwError = e.message; }
            },

            async remove(row) {
                if (!await confirmAction({ title: 'Delete user', message: `Delete ${row.name}? Their tasks will become unassigned.`, confirmText: 'Delete' })) return;
                const res = await fetch(`/users/${row.id}`, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': this.csrf() }});
                if (!res.ok) {
                    const body = await res.json().catch(() => ({}));
                    toast(body.message || 'failed', "error");
                    return;
                }
                this.rows = this.rows.filter(r => r.id !== row.id);
            },
        };
    }
    </script>
</x-layout>
