@php
    use App\Models\Tsr;
    use App\Models\User;

    // Mirrors TsrController::authorizeManager — admin / PM only.
    $canManageTsrs = auth()->user()?->hasRole('admin', 'pm') ?? false;

    $rows = Tsr::with(['eligibleUsers:id,name,role', 'parentTsr:id,name'])->orderBy('order')->orderBy('name')->get()->map(fn ($t) => [
        'id'                  => $t->id,
        'name'                => $t->name,
        'method'              => $t->method,
        'kind'                => $t->kind,
        'order'               => $t->order,
        'parent_tsr_id'       => $t->parent_tsr_id,
        'parent_tsr_name'     => $t->parentTsr?->name,
        'expect_hours'        => $t->expect_hours,
        'actual_hours'        => $t->actual_hours,
        'factor'              => $t->factor,
        'case'                => $t->case,
        'notification_cycle'  => $t->notification_cycle,
        'eligible_user_ids'   => $t->eligibleUsers->pluck('id')->map(fn ($id) => (int) $id)->values(),
        'eligible_users'      => $t->eligibleUsers->map(fn ($u) => [
            'id'   => (int) $u->id,
            'name' => $u->name,
            'role' => $u->role,
        ])->values(),
    ]);

    // The 4-rule case factors — passed to Alpine so the KPI @ area preview
    // matches FactorCalculator::kpiPoint exactly. Single source of truth
    // lives in config/factors.php; if those numbers change, the preview
    // updates with no JS edit.
    $caseFactors = config('factors.case', ['Normal' => 1.0, 'edit' => 0.27, 'redesign' => 0.79]);

    // Candidates who can be made eligible for a TSR: the task executors
    // (engineer / freelancer) plus accountants (for accounting / finance TSRs).
    // A PM who also wears the engineer hat shows up here like a primary engineer.
    // The eligibility modal filters this pool by the TSR's method client-side
    // (accounting/finance → accountants; everything else → engineers/freelancers).
    $eligibleRoles = ['engineer', 'freelancer', 'accountant'];
    $employees = User::with('secondaryRoles')
        ->where(function ($q) use ($eligibleRoles) {
            $q->whereIn('role', $eligibleRoles)
              ->orWhereHas('secondaryRoles', fn ($q) => $q->whereIn('role', $eligibleRoles));
        })
        ->orderBy('name')
        ->get(['id', 'name', 'role'])
        ->map(fn ($u) => [
            'id'    => (int) $u->id,
            'name'  => $u->name,
            // Show the combined role list so it's clear a PM has the engineer hat too.
            'role'  => implode(' · ', $u->roleList()),
            // Lowercased role list — the modal filters the pool by TSR method.
            'roles' => array_map('strtolower', $u->roleList()),
        ])
        ->values();
@endphp

<x-layout heading="TSR Catalog" subheading="{{ $rows->count() }} task types · source of truth for hours, method, and qualified engineers">

    <div x-data="tsrGrid({{ Js::from($rows) }}, {{ Js::from($employees) }}, {{ Js::from($canManageTsrs) }}, {{ Js::from($caseFactors) }})" class="space-y-5">

        <x-page-hero
            eyebrow="Source of truth"
            title='Every task <span class="text-gradient">DNA</span>, defined once.'
            subtitle="Main TSRs carry client/actual hours. Subtask TSRs are labels for subtasks under a phase — they carry no hours (hours come from slicing the parent)."
            tone="emerald">
            @if($canManageTsrs)
            <button @click="adding = true"
                    class="inline-flex items-center gap-1.5 text-sm font-semibold rounded-xl bg-white text-slate-900 hover:scale-[1.03] transition px-4 py-2 shadow-lg">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m-8-8h16"/></svg>
                New TSR
            </button>
            @endif
        </x-page-hero>

        {{-- Add TSR row --}}
        <div x-show="adding" x-cloak x-transition
             class="bg-white border-2 border-dashed border-sky-300 rounded-xl p-4 shadow-sm">
            <div class="grid grid-cols-1 md:grid-cols-5 gap-2">
                <input x-model="draft.name" placeholder="TSR name *" class="text-sm border-slate-300 rounded-lg px-3 py-2 md:col-span-2">
                <select x-model="draft.kind" class="text-sm border-slate-300 rounded-lg px-3 py-2"
                        title="Main = top-level phase with its own hours. Subtask = label-only under a phase.">
                    <option value="main">Main task</option>
                    <option value="subtask">Subtask (no hours)</option>
                </select>
                {{-- Subtask: pick the main TSR it sits under. Main: pick the method. --}}
                <template x-if="draft.kind !== 'subtask'">
                    <select x-model="draft.method" class="text-sm border-slate-300 rounded-lg px-3 py-2">
                        <option>Resp</option><option>waterfall</option><option>agile</option><option>ops</option><option>Finance</option><option>accounting</option>
                    </select>
                </template>
                <template x-if="draft.kind === 'subtask'">
                    <select x-model="draft.parent_tsr_id" class="text-sm border-slate-300 rounded-lg px-3 py-2"
                            title="Which main TSR this subtask sits under — method/factor come from it.">
                        <option value="">— Under main TSR —</option>
                        <template x-for="m in mainRows()" :key="m.id">
                            <option :value="m.id" x-text="m.name"></option>
                        </template>
                    </select>
                </template>
                <input type="number" x-model.number="draft.expect_hours"
                       :disabled="draft.kind === 'subtask'"
                       :placeholder="draft.kind === 'subtask' ? 'n/a' : 'Client hours *'"
                       title="Hours we commit to the client (ignored for subtask TSRs)" min="0"
                       class="text-sm border-slate-300 rounded-lg px-3 py-2 disabled:bg-slate-50 disabled:text-slate-300">
            </div>
            <div class="mt-3 flex items-center gap-2 justify-end">
                <button @click="adding = false; resetDraft()" class="text-xs text-slate-500 hover:text-slate-700 px-3 py-1.5">Cancel</button>
                <button @click="create()" :disabled="!draft.name
                            || (draft.kind === 'main' && !draft.expect_hours)
                            || (draft.kind === 'subtask' && !draft.parent_tsr_id)"
                        class="text-xs font-medium text-white bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 rounded-lg px-3 py-1.5">
                    Save TSR
                </button>
            </div>
            <div x-show="error" x-text="error" class="mt-2 text-xs text-rose-600"></div>
        </div>

        {{-- Eligibility modal --}}
        <div x-show="eligOpen" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div @click.outside="closeElig()"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 scale-95"
                 x-transition:enter-end="opacity-100 scale-100"
                 class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold" x-text="eligIsAccounting() ? 'Eligible accountants' : 'Eligible engineers'"></h3>
                        <p class="text-xs text-slate-500" x-text="eligTask?.name"></p>
                    </div>
                    <button @click="closeElig()" class="text-slate-400 hover:text-slate-700 p-1">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                <div class="p-5">
                    <p class="text-xs text-slate-500 mb-3">
                        <span x-text="eligIsAccounting() ? 'Pick the accountants qualified for this payment task type.' : 'Pick the engineers qualified for this task type.'"></span>
                        When assigning this TSR on a project, only these names will appear in the Assignee dropdown. <strong>Leave empty</strong> to allow anyone in the role.</p>
                    <div class="max-h-72 overflow-y-auto space-y-1 -mx-1">
                        <template x-for="u in eligCandidates()" :key="u.id">
                            <label class="flex items-center gap-3 px-3 py-2 rounded-lg hover:bg-slate-50 cursor-pointer transition">
                                <input type="checkbox" :value="u.id"
                                       :checked="eligSelected.includes(u.id)"
                                       @change="toggleElig(u.id)"
                                       class="rounded border-slate-300 text-indigo-500 focus:ring-indigo-400">
                                <div class="h-7 w-7 rounded-full bg-gradient-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center text-[11px] font-semibold">
                                    <span x-text="u.name[0].toUpperCase()"></span>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <div class="text-sm font-medium truncate" x-text="u.name"></div>
                                    <div class="text-[10px] uppercase tracking-wide text-slate-400" x-text="u.role"></div>
                                </div>
                            </label>
                        </template>
                        <template x-if="eligCandidates().length === 0">
                            <div class="text-sm text-slate-400 text-center py-6" x-text="eligIsAccounting() ? 'No accountants yet.' : 'No engineers yet.'"></div>
                        </template>
                    </div>
                </div>
                <div class="px-5 py-3 border-t border-slate-100 bg-slate-50/50 flex justify-between items-center">
                    <button @click="eligSelected = []" class="text-xs text-slate-500 hover:underline">Clear all (open to everyone)</button>
                    <div class="flex gap-2">
                        <button @click="closeElig()" class="text-sm text-slate-600 hover:text-slate-900 px-4 py-1.5">Cancel</button>
                        <button @click="saveElig()" :disabled="eligBusy"
                                class="text-sm font-semibold text-white bg-gradient-to-r from-emerald-500 to-teal-500 disabled:opacity-50 hover:scale-[1.02] rounded-xl px-4 py-1.5 shadow transition">
                            <span x-show="!eligBusy">Save</span>
                            <span x-show="eligBusy" x-cloak>Saving…</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        {{-- ============ Main TSRs table ============ --}}
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden lift-in lift-in-2">
            <div class="px-4 py-3 bg-violet-50/40 border-b border-slate-200 flex items-center gap-3 flex-wrap">
                <span class="text-[10px] uppercase tracking-widest px-1.5 py-0.5 rounded-full bg-violet-100 text-violet-700">main</span>
                <h3 class="text-sm font-semibold">Main task TSRs</h3>
                <span class="text-xs text-slate-500">Carry hours, case, factor — the time-bearing source for workflow phases.</span>

                {{-- Preview KPI for an arbitrary project area. Drives the
                     "KPI @ area" column on every row. Does not persist —
                     the actual KPI on the sheet uses each project's own
                     area. Quick picks: 400 baseline · 600 · 800 · "—"
                     (sentinel −1 = area doesn't apply, factor too). --}}
                <div class="ml-auto flex items-center gap-2 text-xs"
                     title="Live preview only. The real KPI on a workflow task uses the project's actual area.">
                    <span class="text-slate-500 uppercase tracking-wide text-[10px]">Preview KPI @ area</span>
                    <div class="flex items-center rounded-lg border border-slate-200 bg-white overflow-hidden">
                        <template x-for="opt in [400, 600, 800]" :key="opt">
                            <button @click="previewArea = opt" type="button"
                                    :class="previewArea === opt ? 'bg-violet-100 text-violet-700 font-semibold' : 'text-slate-500 hover:bg-slate-50'"
                                    class="px-2 py-1 text-[11px] tabular-nums border-r border-slate-200 last:border-r-0">
                                <span x-text="opt"></span>
                            </button>
                        </template>
                        <button @click="previewArea = -1" type="button"
                                :class="previewArea === -1 ? 'bg-violet-100 text-violet-700 font-semibold' : 'text-slate-500 hover:bg-slate-50'"
                                class="px-2 py-1 text-[11px] border-l border-slate-200"
                                title="Sentinel: area doesn't apply (sheet's M='-' branch — Baseline × 4, no factor).">—</button>
                    </div>
                    <input type="number" x-model.number="previewArea"
                           min="-1" step="50"
                           class="w-20 text-xs border border-slate-200 rounded-lg px-2 py-1 tabular-nums text-right focus:ring-1 focus:ring-violet-400 focus:outline-none">
                </div>

                <span class="basis-full md:basis-auto text-xs text-slate-500 tabular-nums" x-text="`${mainRows().length} type${mainRows().length === 1 ? '' : 's'}`"></span>
            </div>
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-2 py-2.5 w-8" @if($canManageTsrs) title="Drag rows to reorder" @endif></th>
                        <th class="px-3 py-2.5 text-left">Name</th>
                        <th class="px-3 py-2.5 text-left">Method</th>
                        <th class="px-3 py-2.5 text-right" title="Hours we commit to the client (must be ≥ actual h)">Client h</th>
                        <th class="px-3 py-2.5 text-right" title="Real hours the task takes internally (must be ≤ client h)">Actual h</th>
                        <th class="px-3 py-2.5 text-right" title="Client h − Actual h. Positive = healthy buffer.">Buffer</th>
                        <th class="px-3 py-2.5 text-right">Factor</th>
                        <th class="px-3 py-2.5 text-right text-violet-700"
                            :title="`Live: Baseline × 4 × [1 + (${previewArea} − 400)/800] × factor. Recomputes when Preview area changes.`">
                            <span>KPI @</span>
                            <span x-text="previewArea === -1 ? '—' : previewArea" class="tabular-nums"></span>
                        </th>
                        <th class="px-3 py-2.5 text-left">Case</th>
                        <th class="px-3 py-2.5 text-right" title="Days between coordination reminders while a task built from this TSR sits open awaiting an admin/PM decision. Blank = no reminder. Set on the subtask rows when this phase is broken into subtasks.">Notif. cycle (d)</th>
                        <th class="px-3 py-2.5 text-left">Engineers</th>
                        <th class="px-3 py-2.5 w-12"></th>
                    </tr>
                </thead>
                <tbody x-init="initSortable($el, 'main')">
                    <template x-for="row in mainRows()" :key="row.id">
                        <tr class="border-t border-slate-100" :class="row._saving && 'opacity-60'" :data-tsr-id="row.id">
                            <td class="px-2 py-1.5 w-8 text-center">
                                <span x-show="canManage" :draggable="canManage ? 'true' : 'false'" data-drag-handle
                                      class="inline-block cursor-grab select-none text-slate-300 hover:text-slate-500 active:cursor-grabbing"
                                      title="Drag to reorder">⠿</span>
                            </td>
                            <td class="px-3 py-1.5">
                                <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full font-medium focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed disabled:text-slate-600"
                                       x-model="row.name" @change="save(row, 'name')" :disabled="!canManage">
                            </td>
                            <td class="px-3 py-1.5">
                                <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed"
                                        x-model="row.method" @change="save(row, 'method')" :disabled="!canManage">
                                    <option>Resp</option><option>waterfall</option><option>agile</option><option>ops</option><option>Finance</option><option>accounting</option>
                                </select>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input type="number" min="0"
                                       :class="bufferOk(row) ? '' : 'ring-2 ring-rose-300 bg-rose-50'"
                                       class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-20 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed"
                                       x-model.number="row.expect_hours" @change="save(row, 'expect_hours')" :disabled="!canManage">
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input type="number" min="0"
                                       :class="bufferOk(row) ? '' : 'ring-2 ring-rose-300 bg-rose-50'"
                                       class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-20 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed"
                                       x-model.number="row.actual_hours" @change="save(row, 'actual_hours')" :disabled="!canManage">
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <template x-if="row.expect_hours != null && row.actual_hours != null">
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] tabular-nums"
                                          :class="bufferOk(row) ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
                                          :title="bufferOk(row) ? 'Healthy buffer' : 'Client h must be ≥ actual h'">
                                        <template x-if="!bufferOk(row)">
                                            <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                                        </template>
                                        <span x-text="(row.expect_hours - row.actual_hours) + 'h'"></span>
                                    </span>
                                </template>
                                <span x-show="row.expect_hours == null || row.actual_hours == null" class="text-slate-300">—</span>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input type="number" step="0.01" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-20 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed"
                                       x-model.number="row.factor" @change="save(row, 'factor')" :disabled="!canManage">
                            </td>
                            <td class="px-3 py-1.5 text-right tabular-nums">
                                <template x-if="previewKpi(row) !== null">
                                    <span class="text-violet-700 font-medium" x-text="previewKpi(row)"></span>
                                </template>
                                <template x-if="previewKpi(row) === null">
                                    <span class="text-slate-300" :title="previewKpiReason(row)">—</span>
                                </template>
                            </td>
                            <td class="px-3 py-1.5">
                                <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed"
                                        x-model="row.case" @change="save(row, 'case')" :disabled="!canManage">
                                    <option>Normal</option><option>edit</option><option>redesign</option>
                                </select>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                {{-- Coordination reminder cadence. When this phase is broken
                                     into subtasks the cycle is carried per-subtask (the parent
                                     is just a container), so swap the input for a hint. --}}
                                <template x-if="!hasSubtasks(row)">
                                    <input type="number" min="1" placeholder="—"
                                           class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-16 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed"
                                           x-model.number="row.notification_cycle" @change="save(row, 'notification_cycle')" :disabled="!canManage">
                                </template>
                                <template x-if="hasSubtasks(row)">
                                    <span class="text-[10px] uppercase tracking-wide text-slate-400"
                                          title="This phase is broken into subtasks — set the cycle on each subtask row below.">set on subtasks</span>
                                </template>
                            </td>
                            <td class="px-3 py-1.5">
                                {{-- If this main TSR has subtasks under it, the work is broken
                                     down and engineers are chosen on each subtask. The parent
                                     button is replaced with an informational chip. --}}
                                <template x-if="hasSubtasks(row)">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-indigo-50 text-indigo-700 text-[11px]"
                                          :title="`${subtaskCount(row)} subtask(s) registered — pick engineers on the subtask rows below.`">
                                        <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M7 6h10M7 12h6M7 18h4"/></svg>
                                        broken into <span x-text="subtaskCount(row)"></span> subtask<span x-show="subtaskCount(row) !== 1">s</span>
                                    </span>
                                </template>
                                <template x-if="!hasSubtasks(row)">
                                    <button @click="openElig(row)"
                                            class="group inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border border-slate-200 hover:border-indigo-300 hover:bg-indigo-50/40 transition">
                                        <template x-if="row.eligible_users.length === 0">
                                            <span class="text-[10px] uppercase tracking-wide text-slate-500"
                                                  x-text="['accounting','finance'].includes(String(row.method ?? '').toLowerCase()) ? 'all accountants' : 'all engineers'"></span>
                                        </template>
                                        <template x-if="row.eligible_users.length > 0">
                                            <div class="flex items-center gap-1.5">
                                                <div class="flex -space-x-1.5">
                                                    <template x-for="u in row.eligible_users.slice(0, 3)" :key="u.id">
                                                        <div class="h-5 w-5 rounded-full bg-gradient-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center text-[9px] font-semibold ring-2 ring-white">
                                                            <span x-text="u.name[0].toUpperCase()"></span>
                                                        </div>
                                                    </template>
                                                    <template x-if="row.eligible_users.length > 3">
                                                        <div class="h-5 w-5 rounded-full bg-slate-200 text-slate-700 flex items-center justify-center text-[9px] font-semibold ring-2 ring-white">
                                                            +<span x-text="row.eligible_users.length - 3"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                                <span class="text-[11px] text-slate-600"><span x-text="row.eligible_users.length"></span> engineer<span x-show="row.eligible_users.length !== 1">s</span></span>
                                            </div>
                                        </template>
                                    </button>
                                </template>
                            </td>
                            <td class="px-3 py-1.5 text-right whitespace-nowrap">
                                @if($canManageTsrs)
                                {{-- Convert main → subtask. Blocked (greyed) when this TSR
                                     already has subtask TSRs under it: subtasks can't own
                                     subtasks (one-level hierarchy, enforced server-side too). --}}
                                <template x-if="!hasSubtasks(row)">
                                    <button @click="makeSubtask(row)"
                                            class="text-[11px] text-indigo-700 hover:underline mr-2 align-middle"
                                            title="Convert this main TSR into a subtask (you'll pick its parent next).">→ sub</button>
                                </template>
                                <template x-if="hasSubtasks(row)">
                                    <span class="text-[11px] text-slate-300 mr-2 align-middle cursor-not-allowed"
                                          :title="`Has ${subtaskCount(row)} subtask(s) — move or delete them before converting.`">→ sub</span>
                                </template>
                                <button @click="remove(row)" class="text-slate-400 hover:text-rose-600 align-middle" title="Delete">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                </button>
                                @endif
                            </td>
                        </tr>
                    </template>
                    <tr x-show="mainRows().length === 0">
                        <td colspan="12" class="py-10 text-center text-slate-400">No main TSRs yet — click <strong>+ New TSR</strong>.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        {{-- ============ Subtask TSRs table ============ --}}
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden lift-in lift-in-3">
            <div class="px-4 py-3 bg-indigo-50/40 border-b border-slate-200 flex items-center gap-3">
                <span class="text-[10px] uppercase tracking-widest px-1.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700">subtask</span>
                <h3 class="text-sm font-semibold">Subtask TSRs</h3>
                <span class="text-xs text-slate-500">Labels for subtasks under a main task — they don't carry hours of their own.</span>
                <span class="ml-auto text-xs text-slate-500 tabular-nums" x-text="`${subtaskRows().length} type${subtaskRows().length === 1 ? '' : 's'}`"></span>
            </div>
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-2 py-2.5 w-8" @if($canManageTsrs) title="Drag rows to reorder" @endif></th>
                        <th class="px-3 py-2.5 text-left">Name</th>
                        <th class="px-3 py-2.5 text-left" title="Which main TSR this subtask sits under — method/factor come from it.">Under (main TSR)</th>
                        <th class="px-3 py-2.5 text-right" title="Days between coordination reminders while a subtask of this type sits open awaiting an admin/PM decision. Blank = no reminder.">Notif. cycle (d)</th>
                        <th class="px-3 py-2.5 text-left">Engineers</th>
                        <th class="px-3 py-2.5 w-32 text-right">Promote</th>
                        <th class="px-3 py-2.5 w-12"></th>
                    </tr>
                </thead>
                <tbody x-init="initSortable($el, 'subtask')">
                    <template x-for="row in subtaskRows()" :key="row.id">
                        <tr class="border-t border-slate-100" :class="row._saving && 'opacity-60'" :data-tsr-id="row.id">
                            <td class="px-2 py-1.5 w-8 text-center">
                                <span x-show="canManage" :draggable="canManage ? 'true' : 'false'" data-drag-handle
                                      class="inline-block cursor-grab select-none text-slate-300 hover:text-slate-500 active:cursor-grabbing"
                                      title="Drag to reorder">⠿</span>
                            </td>
                            <td class="px-3 py-1.5">
                                <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full font-medium focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed disabled:text-slate-600"
                                       x-model="row.name" @change="save(row, 'name')" :disabled="!canManage">
                            </td>
                            <td class="px-3 py-1.5">
                                <select x-model="row.parent_tsr_id" @change="save(row, 'parent_tsr_id')"
                                        x-init="$nextTick(() => { $el.value = row.parent_tsr_id })"
                                        :class="row.parent_tsr_id ? 'text-slate-700' : 'text-rose-600'"
                                        class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed"
                                        :disabled="!canManage">
                                    <option value="">— pick a main TSR —</option>
                                    <template x-for="m in mainRows()" :key="m.id">
                                        <option :value="m.id" x-text="m.name"></option>
                                    </template>
                                </select>
                                <span x-show="row.parent_tsr_id" class="text-[10px] uppercase tracking-widest text-slate-400 ml-1"
                                      :title="`Method inherited: ${mainRows().find(m => m.id === row.parent_tsr_id)?.method ?? '—'}`">
                                    method: <span x-text="mainRows().find(m => m.id === row.parent_tsr_id)?.method ?? '—'"></span>
                                </span>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input type="number" min="1" placeholder="—"
                                       class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-16 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-not-allowed"
                                       x-model.number="row.notification_cycle" @change="save(row, 'notification_cycle')" :disabled="!canManage">
                            </td>
                            <td class="px-3 py-1.5">
                                <button @click="openElig(row)"
                                        class="group inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border border-slate-200 hover:border-indigo-300 hover:bg-indigo-50/40 transition">
                                    <template x-if="row.eligible_users.length === 0">
                                        <span class="text-[10px] uppercase tracking-wide text-slate-500">all engineers</span>
                                    </template>
                                    <template x-if="row.eligible_users.length > 0">
                                        <div class="flex items-center gap-1.5">
                                            <div class="flex -space-x-1.5">
                                                <template x-for="u in row.eligible_users.slice(0, 3)" :key="u.id">
                                                    <div class="h-5 w-5 rounded-full bg-gradient-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center text-[9px] font-semibold ring-2 ring-white">
                                                        <span x-text="u.name[0].toUpperCase()"></span>
                                                    </div>
                                                </template>
                                                <template x-if="row.eligible_users.length > 3">
                                                    <div class="h-5 w-5 rounded-full bg-slate-200 text-slate-700 flex items-center justify-center text-[9px] font-semibold ring-2 ring-white">
                                                        +<span x-text="row.eligible_users.length - 3"></span>
                                                    </div>
                                                </template>
                                            </div>
                                            <span class="text-[11px] text-slate-600"><span x-text="row.eligible_users.length"></span> engineer<span x-show="row.eligible_users.length !== 1">s</span></span>
                                        </div>
                                    </template>
                                </button>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                @if($canManageTsrs)
                                <button @click="row.kind = 'main'; save(row, 'kind')"
                                        class="text-[11px] text-violet-700 hover:underline" title="Convert this subtask TSR into a main TSR — gives it hours/case/factor.">
                                    → make main
                                </button>
                                @endif
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                @if($canManageTsrs)
                                <button @click="remove(row)" class="text-slate-400 hover:text-rose-600" title="Delete">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                </button>
                                @endif
                            </td>
                        </tr>
                    </template>
                    <tr x-show="subtaskRows().length === 0">
                        <td colspan="7" class="py-10 text-center text-slate-400">No subtask TSRs yet — add one by setting <strong>Kind = Subtask</strong> when creating.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <script>
    function tsrGrid(initial, employees, canManage, caseFactors) {
        return {
            rows: initial.map(r => ({ ...r, _saving: false })),
            employees,
            // Mirrors config('factors.case') — Normal 1.00 / edit 0.27 /
            // redesign 0.79. Drives the case multiplier in previewKpi.
            caseFactors: caseFactors || { Normal: 1, edit: 0.27, redesign: 0.79 },
            // Mirrors the server-side $canManageTsrs gate (admin / PM only).
            // The Alpine state guards mutation paths so engineers don't get
            // 403 alerts spammed at them; the real authorization is still on
            // TsrController::authorizeManager.
            canManage: !!canManage,
            adding: false,
            error: '',
            draft: { name: '', kind: 'main', method: 'waterfall', parent_tsr_id: '', expect_hours: 0, case: 'Normal' },

            // Area used to live-preview the "KPI @" column. Defaults to 400
            // (the sheet's baseline — area=400 cancels the linear term so the
            // preview equals Baseline × 4 × factor). -1 is the "—" sentinel
            // and drops the factor too. Does NOT persist; the real KPI on a
            // workflow task uses each project's own area.
            previewArea: 400,

            // Eligibility modal
            eligOpen: false,
            eligTask: null,
            eligSelected: [],
            eligBusy: false,

            resetDraft() { this.draft = { name: '', kind: 'main', method: 'waterfall', parent_tsr_id: '', expect_hours: 0, case: 'Normal' }; this.error = ''; },
            csrf() { return document.querySelector('meta[name=csrf-token]').content; },

            // Split helpers so the catalog renders main and subtask TSRs in
            // two distinct tables — they have very different shapes.
            mainRows()    { return this.rows.filter(r => (r.kind ?? 'main') !== 'subtask'); },
            subtaskRows() { return this.rows.filter(r => (r.kind ?? 'main') === 'subtask'); },

            // A main TSR with at least one subtask TSR registered under it
            // has its work broken down — engineers are picked per-subtask,
            // not on the parent.
            hasSubtasks(row) {
                return this.subtaskRows().some(s => String(s.parent_tsr_id) === String(row.id));
            },
            subtaskCount(row) {
                return this.subtaskRows().filter(s => String(s.parent_tsr_id) === String(row.id)).length;
            },

            // Client hours must always be at least the actual internal hours
            // — the gap is the buffer we promise the client. Returning true
            // when either side is null lets the row look neutral while the
            // user is still typing.
            bufferOk(row) {
                if (row.expect_hours == null || row.actual_hours == null) return true;
                return Number(row.expect_hours) >= Number(row.actual_hours);
            },

            // Mirror of FactorCalculator::kpiPoint — keep both in sync.
            //   KPI = Baseline × 4 × [1 + (Area−400)/800] × TSR.factor × case
            //   - method "leave" → null
            //   - area = -1 (sentinel "—") → Baseline × 4 (no factor, no case)
            //   - area null/0 → Baseline × 4 × factor × case (sheet M="" branch)
            //   - no baseline → null (subtask rows etc.)
            previewKpi(row) {
                const baseline = Number(row.expect_hours);
                if (!baseline || baseline <= 0) return null;
                if (String(row.method ?? '').toLowerCase() === 'leave') return null;

                const factor = Number(row.factor ?? 1);
                const cf     = Number(this.caseFactors[row.case ?? 'Normal'] ?? 1);
                const base   = baseline * 4;
                const area   = Number(this.previewArea);

                // Sheet's "-" branch drops every multiplier — case included.
                if (area === -1)         return Math.round(base * 100) / 100;
                if (!area || area <= 0)  return Math.round(base * factor * cf * 100) / 100;

                const areaAdj = 1 + (area - 400) / 800;
                return Math.round(base * areaAdj * factor * cf * 100) / 100;
            },
            previewKpiReason(row) {
                const baseline = Number(row.expect_hours);
                if (!baseline || baseline <= 0) return 'no baseline hours';
                if (String(row.method ?? '').toLowerCase() === 'leave') return 'leave tasks don\'t score KPI';
                return '';
            },

            // Convert a main TSR → subtask. Blocked when it already has subtask
            // TSRs under it (one-level hierarchy; the server enforces it too).
            // Leaves parent_tsr_id null so the row lands in the subtask table
            // with the rose "pick a main TSR" prompt.
            makeSubtask(row) {
                if (!this.canManage) return;
                if (this.hasSubtasks(row)) {
                    toast(`"${row.name}" has subtasks — move or delete them before converting.`, "error");
                    return;
                }
                row.kind = 'subtask';
                this.save(row, 'kind');
            },

            // Native HTML5 drag-and-drop, one binding per <tbody>, scoped so the
            // main and subtask tables reorder independently. Dragging starts only
            // from the ⠿ handle so the inline cell inputs stay usable.
            initSortable(tbody, group) {
                if (!this.canManage) return;
                if (tbody.__sortableBound) return;
                tbody.__sortableBound = true;

                const clearHints = () => tbody.querySelectorAll('tr')
                    .forEach(r => r.classList.remove('ring-2', 'ring-indigo-300', 'ring-inset', 'opacity-40'));

                tbody.addEventListener('dragstart', (e) => {
                    const handle = e.target.closest('[data-drag-handle]');
                    if (!handle) return;
                    const tr = handle.closest('tr');
                    if (!tr || !tbody.contains(tr)) return;
                    tbody.__dragRowId = Number(tr.dataset.tsrId);
                    e.dataTransfer.effectAllowed = 'move';
                    try { e.dataTransfer.setData('text/plain', String(tbody.__dragRowId)); } catch (_) {}
                    tr.classList.add('opacity-40');
                });
                tbody.addEventListener('dragend', () => { clearHints(); tbody.__dragRowId = null; });
                tbody.addEventListener('dragover', (e) => {
                    if (tbody.__dragRowId == null) return;
                    e.preventDefault();
                    e.dataTransfer.dropEffect = 'move';
                    const tr = e.target.closest('tr');
                    if (!tr || !tbody.contains(tr)) return;
                    tbody.querySelectorAll('tr').forEach(r => r.classList.remove('ring-2', 'ring-indigo-300', 'ring-inset'));
                    tr.classList.add('ring-2', 'ring-indigo-300', 'ring-inset');
                });
                tbody.addEventListener('drop', (e) => {
                    e.preventDefault();
                    const tr = e.target.closest('tr');
                    clearHints();
                    if (!tr || !tbody.contains(tr)) return;
                    const dropRowId = Number(tr.dataset.tsrId);
                    const dragRowId = tbody.__dragRowId;
                    tbody.__dragRowId = null;
                    if (!dragRowId || dragRowId === dropRowId) return;
                    this.handleDrop(group, dragRowId, dropRowId);
                });
            },
            async handleDrop(group, dragId, dropId) {
                // Reorder the master array in place; mainRows()/subtaskRows()
                // filter it preserving order, so the table re-renders sorted.
                const fromGlobal = this.rows.findIndex(r => r.id === dragId);
                const toGlobal   = this.rows.findIndex(r => r.id === dropId);
                if (fromGlobal < 0 || toGlobal < 0) return;

                const [moved] = this.rows.splice(fromGlobal, 1);
                const adjusted = fromGlobal < toGlobal ? toGlobal - 1 : toGlobal;
                this.rows.splice(adjusted, 0, moved);

                // Persist the new order for just this table's kind.
                const isSub = group === 'subtask';
                const ids = this.rows
                    .filter(r => ((r.kind ?? 'main') === 'subtask') === isSub)
                    .map(r => r.id);

                try {
                    const res = await fetch('/tsrs/reorder', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ ids }),
                    });
                    if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || `HTTP ${res.status}`);
                } catch (e) {
                    toast('Reorder failed: ' + e.message, "error");
                }
            },

            openElig(row) {
                if (!this.canManage) return;
                this.eligTask     = row;
                this.eligSelected = [...(row.eligible_user_ids || [])];
                this.eligOpen     = true;
            },
            // Accounting / finance TSRs are accountant work — the eligibility
            // pool flips to accountants for them.
            eligIsAccounting() {
                const m = String(this.eligTask?.method ?? '').toLowerCase();
                return m === 'accounting' || m === 'finance';
            },
            // The candidate pool for the currently-edited TSR, filtered by its
            // method: accounting/finance → accountants; everything else →
            // engineers + freelancers. Mirrors the project-detail assignee picker.
            eligCandidates() {
                const want = this.eligIsAccounting()
                    ? ['accountant']
                    : ['engineer', 'freelancer'];
                return this.employees.filter(u => (u.roles || []).some(r => want.includes(r)));
            },
            closeElig() {
                this.eligOpen = false; this.eligTask = null; this.eligSelected = [];
            },
            toggleElig(id) {
                const idx = this.eligSelected.indexOf(id);
                if (idx >= 0) this.eligSelected.splice(idx, 1);
                else          this.eligSelected.push(id);
            },
            async saveElig() {
                this.eligBusy = true;
                try {
                    const res = await fetch(`/tsrs/${this.eligTask.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ eligible_user_ids: this.eligSelected }),
                    });
                    if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'failed');
                    const fresh = await res.json();
                    this.eligTask.eligible_user_ids = (fresh.eligible_users || []).map(u => u.id);
                    this.eligTask.eligible_users    = fresh.eligible_users || [];
                    this.closeElig();
                } catch (e) {
                    toast(e.message, "error");
                } finally {
                    this.eligBusy = false;
                }
            },

            async create() {
                if (!this.canManage) return;
                this.error = '';
                try {
                    const payload = Object.fromEntries(Object.entries(this.draft).filter(([,v]) => v !== '' && v !== null));
                    const res = await fetch('/tsrs', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || JSON.stringify(body.errors || body));
                    }
                    const fresh = await res.json();
                    this.rows.push({ ...fresh, eligible_users: [], eligible_user_ids: [], _saving: false });
                    this.adding = false;
                    this.resetDraft();
                } catch (e) { this.error = e.message; }
            },
            async save(row, field) {
                if (!this.canManage) return;
                row._saving = true;
                try {
                    let value = row[field];
                    if (value === '') value = null;
                    // Coerce IDs to numbers — the server's `integer` rule
                    // tolerates strings, but other places may not.
                    if (field === 'parent_tsr_id' && value !== null) value = Number(value);
                    const payload = { [field]: value };

                    const res = await fetch(`/tsrs/${row.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        const detail = body.errors ? Object.values(body.errors).flat().join(' ') : (body.message || `HTTP ${res.status}`);
                        throw new Error(`Save failed: ${detail}`);
                    }
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },
            async remove(row) {
                if (!this.canManage) return;
                if (!await confirmAction({ title: 'Delete TSR', message: `Delete TSR "${row.name}"?`, confirmText: 'Delete' })) return;
                const res = await fetch(`/tsrs/${row.id}`, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                if (res.ok) this.rows = this.rows.filter(r => r.id !== row.id);
            },
        };
    }
    </script>
</x-layout>
