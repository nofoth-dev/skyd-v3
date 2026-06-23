@php
    use App\Models\AdHocTask;
    use App\Models\User;

    $me        = auth()->user();
    $canManage = $me?->hasRole('admin', 'pm') ?? false;

    // Managers see everyone's extras; everyone else sees their own queue.
    // This matches what /ad-hoc-tasks (index) returns server-side so the
    // page never shows a row the API won't let the user edit.
    $rows = AdHocTask::with(['assignee:id,name,role', 'tsr:id,name', 'client:id,name,status'])
        ->when(! $canManage, fn ($q) => $q->where('assigned_to', $me?->id))
        ->latest('assigned_date')
        ->latest('id')
        ->get()
        ->map(fn (AdHocTask $t) => [
            'id'              => $t->id,
            'name'            => $t->name,
            'description'     => $t->description,
            'assigned_to'     => $t->assigned_to,
            'assignee_name'   => $t->assignee?->name,
            'assignee_role'   => $t->assignee?->role,
            'tsr_id'          => $t->tsr_id,
            'tsr_name'        => $t->tsr?->name,
            'client_id'       => $t->client_id,
            'client_name'     => $t->client?->name,
            'client_status'   => $t->client?->status,
            'client_hours'    => (float) ($t->client_hours ?? 0),
            'actual_hours'    => $t->actual_hours !== null ? (float) $t->actual_hours : null,
            'kpi_point'       => $t->kpi_point !== null ? (float) $t->kpi_point : null,
            'assigned_date'   => optional($t->assigned_date)->format('Y-m-d'),
            'status'          => $t->status,
            'employee_status' => $t->employee_status,
            // The Alpine state uses _isMine to decide whether an engineer
            // can inline-edit their own row's employee_status. Without
            // this flag the canEditEmployeeStatus() check always falls
            // back to the read-only chip.
            '_isMine'         => $me && $t->assigned_to === $me->id,
        ])
        ->all();

    $employees = User::orderBy('name')
        ->get(['id', 'name', 'role'])
        ->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->name, 'role' => $u->role])
        ->all();

    // TSR catalog for the "spin off a single TSR" picker. Selecting one
    // pre-fills the task name + both hour bases (expect_hours -> Client h,
    // actual_hours -> Actual h) AND auto-scores KPI from the TSR baseline ×
    // factor. The extra keeps its own raw copies after that.
    $tsrs = \App\Models\Tsr::orderBy('name')
        ->get(['id', 'name', 'expect_hours', 'actual_hours', 'factor', 'method'])
        ->map(fn ($t) => [
            'id'           => (int) $t->id,
            'name'         => $t->name,
            'expect_hours' => (float) $t->expect_hours,
            'actual_hours' => $t->actual_hours !== null ? (float) $t->actual_hours : null,
            'factor'       => (float) ($t->factor ?? 1.0),
            'method'       => (string) $t->method,
        ])
        ->all();

    // KPI scale (KPI = hours × scale) — server-authoritative, mirrored here so
    // the field auto-fills live as the user picks a TSR / edits Client h.
    $kpiScale = (float) config('factors.kpi.scale', 4);

    // Client roster for the "Existing client" target. Prospects are included
    // (you can log more work against a prospect before converting it).
    $clients = \App\Models\client::orderBy('name')
        ->get(['id', 'name', 'status'])
        ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'status' => $c->status])
        ->all();
@endphp

<x-layout heading="Extras" subheading="Standalone tasks — not tied to any project, workflow, or TSR. Count toward employee KPI.">

    <div x-data="extrasPanel({{ Js::from($rows) }}, {{ Js::from($employees) }}, {{ Js::from($tsrs) }}, {{ Js::from($clients) }}, {{ $canManage ? 'true' : 'false' }}, {{ $kpiScale }})" class="space-y-5">

        <x-page-hero
            eyebrow="One-offs"
            title='Track <span class="text-gradient">extra</span> work outside the pipeline.'
            subtitle="Internal errands, R&amp;D spikes, paid leave logging — anything that doesn't belong to a project but should still count toward the employee's KPI."
            tone="rose">
            @if($canManage)
                <button @click="openCreate()"
                        class="inline-flex items-center gap-1.5 text-sm font-semibold rounded-xl bg-white text-slate-900 hover:scale-[1.03] active:scale-100 transition px-4 py-2 shadow-lg">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m-8-8h16"/></svg>
                    New extra
                </button>
            @endif
        </x-page-hero>

        {{-- ============ Create / edit modal ============ --}}
        <div x-show="modalOpen" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div @click.outside="cancelEdit()" class="bg-white rounded-2xl shadow-2xl w-full max-w-xl">
                <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
                    <h2 class="text-base font-semibold tracking-tight">
                        <span x-show="!draft.id">New extra task</span>
                        <span x-show="draft.id" x-cloak>Edit extra task</span>
                    </h2>
                    <button @click="cancelEdit()" class="text-slate-400 hover:text-slate-700">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                <div class="px-6 py-5 space-y-4">
                    {{-- Who is this extra for? office (internal) / an existing
                         client / a brand-new prospect (created on save). --}}
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">For</label>
                        <div class="grid grid-cols-3 gap-1 p-0.5 bg-slate-100 rounded-lg text-xs font-medium">
                            <template x-for="opt in [{v:'office',l:'Office'},{v:'existing',l:'Existing client'},{v:'prospect',l:'New prospect'}]" :key="opt.v">
                                <button type="button" @click="draft.target = opt.v; onTargetChange()"
                                        class="rounded-md py-1.5 transition"
                                        :class="draft.target === opt.v ? 'bg-white shadow text-slate-900' : 'text-slate-500 hover:text-slate-700'"
                                        x-text="opt.l"></button>
                            </template>
                        </div>
                    </div>
                    <div x-show="draft.target === 'existing'" x-cloak>
                        <label class="block text-xs font-medium text-slate-600 mb-1">Client <span class="text-rose-500">*</span></label>
                        <select x-model.number="draft.client_id"
                                class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                            <option :value="null">— select client —</option>
                            <template x-for="c in clients" :key="c.id">
                                <option :value="c.id" x-text="c.name + (c.status === 'prospect' ? ' (prospect)' : '')"></option>
                            </template>
                        </select>
                    </div>
                    <div x-show="draft.target === 'prospect'" x-cloak class="grid grid-cols-2 gap-3">
                        <div class="col-span-2">
                            <label class="block text-xs font-medium text-slate-600 mb-1">New prospect name <span class="text-rose-500">*</span></label>
                            <input x-model="draft.new_client_name" placeholder="e.g. Horizon Developments"
                                   class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1">Email</label>
                            <input type="email" x-model="draft.new_client_email"
                                   class="w-full text-sm border-slate-300 rounded-lg px-3 py-2">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1">Phone</label>
                            <input x-model="draft.new_client_phone"
                                   class="w-full text-sm border-slate-300 rounded-lg px-3 py-2">
                        </div>
                        <p class="col-span-2 text-[11px] text-slate-400">A <strong>prospect</strong> is created on save — convert it to a real client later from the Clients page.</p>
                    </div>

                    {{-- Optional: spin off a single TSR from the catalog. Picking
                         one pre-fills the name + Client h / Actual h from the TSR,
                         all still editable. The extra never joins a workflow. --}}
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">From TSR
                            <span class="text-slate-400 font-normal">(optional — pre-fills name + hours)</span></label>
                        <select x-model.number="draft.tsr_id" @change="applyTsr()"
                                class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                            <option :value="null">— free-form (no TSR) —</option>
                            <template x-for="t in tsrs" :key="t.id">
                                <option :value="t.id" x-text="t.name"></option>
                            </template>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">Task name <span class="text-rose-500">*</span></label>
                        <input x-model="draft.name" placeholder="e.g. Re-organize archive room"
                               class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">Description</label>
                        <textarea x-model="draft.description" rows="2"
                                  class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-rose-400 focus:border-rose-400"></textarea>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1">Assignee</label>
                            <select x-model.number="draft.assigned_to"
                                    class="w-full text-sm border-slate-300 rounded-lg px-3 py-2">
                                <option :value="null">— unassigned —</option>
                                <template x-for="emp in employees" :key="emp.id">
                                    <option :value="emp.id" x-text="`${emp.name} (${emp.role})`"></option>
                                </template>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1">Assigned date</label>
                            <input type="date" x-model="draft.assigned_date"
                                   class="w-full text-sm border-slate-300 rounded-lg px-3 py-2">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1" title="Client h (K) — the billed hours. Raw for extras (no factor math).">Client h</label>
                            <input type="number" step="0.25" min="0" x-model.number="draft.client_hours" @input="recomputeKpi()"
                                   class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 tabular-nums text-right">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1" title="Actual h — the firm's real effort. Raw for extras (no factor math).">Actual h</label>
                            <input type="number" step="0.25" min="0" x-model.number="draft.actual_hours"
                                   class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 tabular-nums text-right">
                        </div>
                        <div>
                            <label class="text-xs font-medium text-slate-600 mb-1 flex items-center gap-1"
                                   title="Auto-scored: from the TSR (baseline × 4 × factor) or, free-form, Client h × 4. Edit to override.">
                                KPI point
                                <span x-show="kpiAuto" class="text-[10px] font-normal text-emerald-600">auto</span>
                                <button type="button" x-show="!kpiAuto" @click="kpiAuto = true; recomputeKpi()"
                                        class="text-[10px] font-normal text-rose-500 hover:underline">reset auto</button>
                            </label>
                            <input type="number" step="0.5" x-model.number="draft.kpi_point" @input="kpiAuto = false"
                                   class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 tabular-nums text-right">
                        </div>
                    </div>
                    <div x-show="error" x-cloak class="text-xs text-rose-600" x-text="error"></div>
                </div>
                <div class="px-6 py-3 border-t border-slate-100 flex items-center justify-end gap-2">
                    <button @click="cancelEdit()" class="text-xs text-slate-500 hover:text-slate-700 px-3 py-1.5">Cancel</button>
                    <button @click="save()" :disabled="!draft.name || saving || (draft.target === 'existing' && !draft.client_id) || (draft.target === 'prospect' && !draft.new_client_name)"
                            class="text-xs font-medium text-white bg-rose-500 hover:bg-rose-600 disabled:opacity-50 rounded-lg px-3 py-1.5">
                        <span x-show="!saving">Save</span>
                        <span x-show="saving" x-cloak>Saving…</span>
                    </button>
                </div>
            </div>
        </div>

        {{-- ============ List ============ --}}
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-x-auto">
            <table class="w-full text-sm min-w-[820px]">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-left">Task</th>
                        <th class="px-3 py-2 text-left">Assignee</th>
                        <th class="px-3 py-2">Date</th>
                        <th class="px-3 py-2 text-right">Client h</th>
                        <th class="px-3 py-2 text-right">Actual h</th>
                        <th class="px-3 py-2 text-right">KPI</th>
                        <th class="px-3 py-2">Status</th>
                        <th class="px-3 py-2">Employee</th>
                        @if($canManage)
                            <th class="px-3 py-2 w-20"></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    <template x-for="row in rows" :key="row.id">
                        <tr class="border-t border-slate-100 hover:bg-rose-50/30">
                            <td class="px-3 py-2">
                                <div class="font-medium" x-text="row.name"></div>
                                <div class="text-xs text-slate-500 line-clamp-1" x-text="row.description || ''"></div>
                                <template x-if="row.tsr_name">
                                    <div class="text-[10px] text-rose-500 mt-0.5">↳ TSR: <span x-text="row.tsr_name"></span></div>
                                </template>
                                <template x-if="row.client_name">
                                    <div class="text-[10px] mt-0.5"
                                         :class="row.client_status === 'prospect' ? 'text-amber-600' : 'text-emerald-600'">
                                        <span x-text="row.client_status === 'prospect' ? '◐ prospect: ' : '● client: '"></span><span x-text="row.client_name"></span>
                                    </div>
                                </template>
                            </td>
                            <td class="px-3 py-2 text-slate-600">
                                <span x-text="row.assignee_name || '— unassigned —'"></span>
                                <template x-if="row.assignee_role">
                                    <span class="ml-1 text-[10px] uppercase tracking-wide text-slate-400" x-text="row.assignee_role"></span>
                                </template>
                            </td>
                            <td class="px-3 py-2 text-slate-500 tabular-nums" x-text="row.assigned_date ?? '—'"></td>
                            <td class="px-3 py-2 text-right tabular-nums" x-text="row.client_hours.toFixed(2)"></td>
                            <td class="px-3 py-2 text-right tabular-nums text-slate-500" x-text="row.actual_hours !== null ? row.actual_hours.toFixed(2) : '—'"></td>
                            <td class="px-3 py-2 text-right tabular-nums text-violet-700 font-medium">
                                <span x-text="row.kpi_point !== null ? row.kpi_point.toFixed(2) : '—'"></span>
                            </td>
                            {{-- Lifecycle status (open / in_progress / done /
                                 cancelled). Editable inline by admin/PM so
                                 they can flip a row to "done" without
                                 opening the full edit modal. Engineers see
                                 it as a read-only chip — they own
                                 employee_status, not the lifecycle. --}}
                            <td class="px-3 py-2">
                                @if($canManage)
                                    <select x-model="row.status" @change="saveStatus(row)"
                                            class="text-xs border-slate-300 rounded px-2 py-0.5 focus:ring-2 focus:ring-rose-400 focus:border-rose-400 focus:outline-none"
                                            :class="row.status === 'done' ? 'bg-emerald-50 text-emerald-700'
                                                  : row.status === 'in_progress' ? 'bg-indigo-50 text-indigo-700'
                                                  : row.status === 'cancelled' ? 'bg-slate-100 text-slate-500'
                                                  : 'bg-amber-50 text-amber-700'">
                                        <option value="open">open</option>
                                        <option value="in_progress">in progress</option>
                                        <option value="done">done</option>
                                        <option value="cancelled">cancelled</option>
                                    </select>
                                @else
                                    <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide"
                                          :class="row.status === 'done' ? 'bg-emerald-100 text-emerald-700'
                                                : row.status === 'in_progress' ? 'bg-indigo-100 text-indigo-700'
                                                : row.status === 'cancelled' ? 'bg-slate-100 text-slate-500'
                                                : 'bg-amber-100 text-amber-700'"
                                          x-text="row.status.replace('_',' ')"></span>
                                @endif
                            </td>
                            <td class="px-3 py-2">
                                <template x-if="canEditEmployeeStatus(row)">
                                    <select x-model="row.employee_status" @change="saveEmployeeStatus(row)"
                                            class="text-xs border-slate-300 rounded px-2 py-0.5">
                                        <option value="to_do">to do</option>
                                        <option value="in_progress">in progress</option>
                                        <option value="done">done</option>
                                    </select>
                                </template>
                                <template x-if="!canEditEmployeeStatus(row)">
                                    <span class="text-xs text-slate-500" x-text="row.employee_status.replace('_',' ')"></span>
                                </template>
                            </td>
                            @if($canManage)
                                <td class="px-3 py-2 text-right">
                                    <button @click="openEdit(row)" class="text-indigo-600 hover:underline text-xs mr-2">Edit</button>
                                    <button x-show="!row._armed && !row._deleting"
                                            @click="armDelete(row)"
                                            class="text-slate-400 hover:text-rose-600" title="Delete">
                                        <svg class="h-4 w-4 inline" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                    </button>
                                    <button x-show="row._armed && !row._deleting" x-cloak
                                            @click="remove(row)"
                                            class="text-[10px] font-semibold px-2 py-0.5 rounded bg-rose-600 text-white hover:bg-rose-700"
                                            title="Click again to confirm.">Confirm</button>
                                    <span x-show="row._deleting" x-cloak class="text-[10px] text-slate-400 italic">deleting…</span>
                                </td>
                            @endif
                        </tr>
                    </template>
                    <tr x-show="rows.length === 0">
                        <td :colspan="{{ $canManage ? 9 : 8 }}" class="py-12 text-center text-slate-400">
                            @if($canManage)
                                No extra tasks yet — click <strong>+ New extra</strong> to log one.
                            @else
                                No extras assigned to you.
                            @endif
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <script>
        function extrasPanel(initialRows, employees, tsrs, clients, canManage, kpiScale) {
            // Initial-draft shape inlined as a const so the object literal
            // below doesn't try to call `this.emptyDraft()` during its own
            // construction — `this` isn't bound to the panel object yet at
            // that point, which used to silently break Alpine init and
            // leave the entire page non-interactive (no working buttons).
            const initialDraft = () => ({
                id: null, tsr_id: null, name: '', description: '', assigned_to: null,
                client_hours: 0, actual_hours: null, kpi_point: null, assigned_date: null,
                target: 'office', client_id: null,
                new_client_name: '', new_client_email: '', new_client_phone: '',
            });

            return {
                rows: initialRows.map(r => ({ ...r, _armed: false, _deleting: false, _armTimer: null })),
                employees,
                tsrs,
                clients,
                canManage,
                kpiScale: Number(kpiScale) || 4,
                // KPI auto-fills from the TSR / Client h while this is true; a
                // manual edit to the KPI field flips it off so we stop clobbering
                // the override. "reset auto" turns it back on.
                kpiAuto: true,
                modalOpen: false,
                draft: initialDraft(),
                saving: false,
                error: '',

                emptyDraft() {
                    return initialDraft();
                },
                openCreate() {
                    this.draft = this.emptyDraft();
                    this.kpiAuto = true;   // fresh extra → auto-score from inputs
                    this.error = '';
                    this.modalOpen = true;
                },
                openEdit(row) {
                    // Base on emptyDraft so the new-prospect fields exist even
                    // for rows that were saved without them; pick the target
                    // from whether the row already links a client.
                    this.draft = { ...this.emptyDraft(), ...row, target: row.client_id ? 'existing' : 'office' };
                    this.kpiAuto = false;  // respect the stored KPI; don't re-clobber on open
                    this.error = '';
                    this.modalOpen = true;
                },
                cancelEdit() {
                    this.modalOpen = false;
                    this.draft = this.emptyDraft();
                    this.error = '';
                },

                // Spin off a single TSR: pre-fill name + both hour bases from
                // the catalog row. Name is only filled when still blank so a
                // name the user already typed isn't clobbered. Actual h falls
                // back to the TSR's Client h base when it has no separate value.
                applyTsr() {
                    const t = this.tsrs.find(x => x.id === this.draft.tsr_id);
                    // Clearing the TSR (back to free-form) → re-score off Client h.
                    if (!t) { this.recomputeKpi(); return; }
                    if (!this.draft.name) this.draft.name = t.name;
                    this.draft.client_hours = t.expect_hours;
                    this.draft.actual_hours = t.actual_hours ?? t.expect_hours;
                    this.recomputeKpi();
                },

                // Mirror AdHocTaskController::resolveKpi so the field shows the
                // value the server will store. From a TSR: baseline × scale ×
                // factor (no project ⇒ no area, case Normal). Free-form: Client
                // h × scale. Skipped once the user overrides KPI by hand.
                recomputeKpi() {
                    if (!this.kpiAuto) return;
                    const t = this.draft.tsr_id ? this.tsrs.find(x => x.id === this.draft.tsr_id) : null;
                    let kpi;
                    if (t) {
                        if ((t.method || '').toLowerCase() === 'leave' || !(t.expect_hours > 0)) {
                            kpi = null;
                        } else {
                            kpi = (t.expect_hours || 0) * this.kpiScale * (t.factor ?? 1);
                        }
                    } else {
                        kpi = (Number(this.draft.client_hours) || 0) * this.kpiScale;
                    }
                    this.draft.kpi_point = kpi === null ? null : Math.round(kpi * 100) / 100;
                },

                // Clear the fields that don't apply to the chosen target so a
                // stale client_id / prospect name isn't submitted by accident.
                onTargetChange() {
                    if (this.draft.target !== 'existing') this.draft.client_id = null;
                    if (this.draft.target !== 'prospect') {
                        this.draft.new_client_name = '';
                        this.draft.new_client_email = '';
                        this.draft.new_client_phone = '';
                    }
                },

                csrf() { return document.querySelector('meta[name=csrf-token]').content; },

                async save() {
                    this.saving = true;
                    this.error = '';
                    try {
                        const isEdit = !!this.draft.id;
                        const url    = isEdit ? `/ad-hoc-tasks/${this.draft.id}` : '/ad-hoc-tasks';
                        const method = isEdit ? 'PATCH' : 'POST';
                        const res = await fetch(url, {
                            method,
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                            body: JSON.stringify(this.draft),
                        });
                        if (!res.ok) {
                            const body = await res.json().catch(() => ({}));
                            throw new Error(body.message || JSON.stringify(body.errors || body));
                        }
                        const fresh = await res.json();
                        const normalized = this.normalize(fresh);
                        if (isEdit) {
                            const i = this.rows.findIndex(r => r.id === fresh.id);
                            if (i >= 0) this.rows.splice(i, 1, normalized);
                        } else {
                            this.rows.unshift(normalized);
                        }
                        this.modalOpen = false;
                        this.draft = this.emptyDraft();
                    } catch (e) {
                        this.error = e.message;
                    } finally {
                        this.saving = false;
                    }
                },

                normalize(api) {
                    return {
                        id: api.id,
                        name: api.name,
                        description: api.description,
                        assigned_to: api.assigned_to,
                        assignee_name: api.assignee?.name ?? null,
                        assignee_role: api.assignee?.role ?? null,
                        tsr_id: api.tsr_id ?? null,
                        tsr_name: api.tsr?.name ?? null,
                        client_id: api.client_id ?? null,
                        client_name: api.client?.name ?? null,
                        client_status: api.client?.status ?? null,
                        client_hours: Number(api.client_hours ?? 0),
                        actual_hours: api.actual_hours !== null && api.actual_hours !== undefined ? Number(api.actual_hours) : null,
                        kpi_point: api.kpi_point !== null && api.kpi_point !== undefined ? Number(api.kpi_point) : null,
                        assigned_date: api.assigned_date ? String(api.assigned_date).slice(0, 10) : null,
                        status: api.status,
                        employee_status: api.employee_status,
                        _armed: false, _deleting: false, _armTimer: null,
                    };
                },

                canEditEmployeeStatus(row) {
                    // Assignee can flip their own employee_status; managers
                    // can flip anyone's via the full edit modal.
                    return row.assignee_name && (this.canManage || row._isMine);
                },

                async saveEmployeeStatus(row) {
                    try {
                        const res = await fetch(`/ad-hoc-tasks/${row.id}`, {
                            method: 'PATCH',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                            body: JSON.stringify({ employee_status: row.employee_status }),
                        });
                        if (!res.ok) throw new Error('save failed');
                    } catch (e) { toast(e.message, "error"); }
                },

                // Admin/PM inline-edit for the lifecycle status column
                // (open / in_progress / done / cancelled). Mirrors
                // saveEmployeeStatus — small focused PATCH that only ships
                // the changed field.
                async saveStatus(row) {
                    try {
                        const res = await fetch(`/ad-hoc-tasks/${row.id}`, {
                            method: 'PATCH',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                            body: JSON.stringify({ status: row.status }),
                        });
                        if (!res.ok) {
                            const body = await res.json().catch(() => ({}));
                            throw new Error(body.message || `save failed (HTTP ${res.status})`);
                        }
                    } catch (e) { toast(e.message, "error"); }
                },

                // Two-stage delete — same UX as projects page so a stray
                // click never blows away the row.
                armDelete(row) {
                    row._armed = true;
                    if (row._armTimer) clearTimeout(row._armTimer);
                    row._armTimer = setTimeout(() => { row._armed = false; }, 4000);
                },
                async remove(row) {
                    if (row._deleting) return;
                    row._deleting = true;
                    row._armed = false;
                    if (row._armTimer) clearTimeout(row._armTimer);
                    try {
                        const res = await fetch(`/ad-hoc-tasks/${row.id}`, {
                            method: 'DELETE',
                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        });
                        if (res.ok) {
                            this.rows = this.rows.filter(r => r.id !== row.id);
                        } else {
                            row._deleting = false;
                            const body = await res.json().catch(() => ({}));
                            toast(body.message || `Delete failed (HTTP ${res.status}).`, "error");
                        }
                    } catch (e) {
                        row._deleting = false;
                        toast(`Delete failed: ${e.message}`, "error");
                    }
                },
            };
        }
    </script>
</x-layout>
