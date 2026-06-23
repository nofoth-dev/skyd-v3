@php
    use App\Models\client as ClientModel;
    use App\Models\Project;
    use App\Models\WorkflowTemplate;

    // Mirrors ProjectController::authorizeManager — admin / PM only.
    // BD is read-only here (view projects, no create/edit/delete).
    $canManageProjects = auth()->user()?->canManageProjects() ?? false;

    $clients = ClientModel::orderBy('name')->get(['id', 'name'])->map(fn ($c) => [
        'id'   => (string) $c->id,
        'name' => $c->name,
    ]);
    $templates = WorkflowTemplate::where('is_active', true)->withCount('tasks')->orderBy('name')->get()->map(fn ($t) => [
        'id'          => $t->id,
        'name'        => $t->name,
        'description' => $t->description,
        'tasks_count' => $t->tasks_count,
    ]);

    // Same lighten-the-load trick as CRM: counts come from a single
    // aggregate query keyed by project_id, not from eager-loading every
    // workflow task per row. With 100 projects × 28 tasks each, the
    // previous shape pulled ~2,800 rows just to render progress bars.
    $projectTaskStats = \App\Models\WorkflowTask::query()
        ->join('workflows', 'workflows.id', '=', 'workflow_tasks.workflow_id')
        ->selectRaw('workflows.project_id as pid, count(*) as total, '
            . "sum(case when workflow_tasks.status = 'done' then 1 else 0 end) as done")
        ->groupBy('workflows.project_id')
        ->get()
        ->keyBy('pid');

    $rows = Project::with(['client:id,name', 'workflow:id,project_id,status'])
        ->latest()
        ->get()
        ->map(function ($p) use ($projectTaskStats) {
            $stats = $projectTaskStats->get($p->id);
            $done  = (int) ($stats->done ?? 0);
            $total = (int) ($stats->total ?? 0);
            return [
            'id'              => $p->id,
            'name'            => $p->name,
            'client_id'       => $p->client_id !== null ? (string) $p->client_id : '',
            'client'          => $p->client?->name,
            'status'          => $p->status,
            'priority'        => $p->priority,
            'address'         => $p->address,
            'lod'             => $p->lod,
            'area'            => $p->area,
            'sign_date'       => optional($p->sign_date)->format('Y-m-d'),
            'start_date'      => optional($p->start_date)->format('Y-m-d'),
            'has_workflow'    => (bool) $p->workflow,
            'workflow_status' => $p->workflow?->status,
            'tasks_done'      => $done,
            'tasks_total'     => $total,
            'progress'        => $total > 0 ? (int) round($done / $total * 100) : 0,
        ];
    });
@endphp

<x-layout heading="Projects" subheading="{{ $rows->count() }} total{{ $canManageProjects ? ' · click any cell to edit' : ' · read-only' }} · click row to open">

    <div x-data="projectsGrid({{ Js::from($rows) }}, {{ Js::from($clients) }}, {{ Js::from($templates) }})" class="space-y-5">

        <x-page-hero
            eyebrow="Workspace"
            title='Run every project on <span class="text-gradient">autopilot</span>.'
            subtitle="One project, one client, one workflow. Pick a template at creation and the tasks start themselves."
            tone="indigo">
            @if($canManageProjects)
            <button @click="adding = true"
                    class="inline-flex items-center gap-1.5 text-sm font-semibold rounded-xl bg-white text-slate-900 hover:scale-[1.03] active:scale-100 transition px-4 py-2 shadow-lg">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m-8-8h16"/></svg>
                New project
            </button>
            @endif
        </x-page-hero>

        {{-- ============ New Project modal ============ --}}
        <div x-show="adding" x-cloak
             x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4 sm:p-6">
            <div @click.outside="cancel()"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 translate-y-4 scale-95"
                 x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                 class="relative bg-white rounded-2xl shadow-2xl w-full max-w-3xl max-h-[90vh] overflow-hidden flex flex-col">

                {{-- Modal header --}}
                <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
                    <div>
                        <h2 class="text-base font-semibold tracking-tight">New project</h2>
                        <p class="text-xs text-slate-500 mt-0.5">Set up the project and pick a workflow template to apply on creation.</p>
                    </div>
                    <button @click="cancel()" class="p-1.5 text-slate-400 hover:text-slate-700 rounded-lg hover:bg-slate-100">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                {{-- Modal body --}}
                <div class="px-6 py-5 overflow-y-auto space-y-6">

                    {{-- Section: Basics --}}
                    <section>
                        <div class="text-[11px] uppercase tracking-widest text-slate-400 font-medium mb-3">Basics</div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-slate-600 mb-1">Project name <span class="text-rose-500">*</span></label>
                                <input x-model="draft.name"
                                       placeholder="e.g. Acme HQ — Tower A"
                                       class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Client <span class="text-rose-500">*</span></label>
                                <select x-model="draft.client_id"
                                        class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                                    <option value="">— Choose client —</option>
                                    <template x-for="c in clients" :key="c.id">
                                        <option :value="c.id" x-text="c.name"></option>
                                    </template>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Status</label>
                                <select x-model="draft.status"
                                        class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                                    <option value="in_progress">In progress</option>
                                    <option value="waiting">Waiting</option>
                                    <option value="done">Done</option>
                                    <option value="declined">Declined</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Priority</label>
                                <select x-model="draft.priority"
                                        class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                                    <option value="standard">standard · 100%</option>
                                    <option value="priority">priority · 80%</option>
                                    <option value="critical">critical · 65%</option>
                                </select>
                                <p class="text-[10px] text-slate-400 mt-1">R4 — compresses client-promised hours</p>
                            </div>
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-slate-600 mb-1">Site address</label>
                                <input x-model="draft.address"
                                       placeholder="e.g. Al Khuwair, Muscat"
                                       class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                            </div>
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-slate-600 mb-1">Contract value (OMR)</label>
                                <input type="number" min="0" step="0.01" x-model.number="draft.contract_value"
                                       placeholder="e.g. 25000"
                                       class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition tabular-nums">
                                <p class="text-[10px] text-slate-400 mt-1">Used by Won-Contract milestone tasks to auto-create payment rows (33% / 66% / 100% of this value). Leave blank if not yet agreed.</p>
                            </div>
                        </div>
                    </section>

                    {{-- Section: Details --}}
                    <section>
                        <div class="text-[11px] uppercase tracking-widest text-slate-400 font-medium mb-3">Details</div>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">LOD</label>
                                <select x-model="draft.lod"
                                        class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                                    <option value="200">200</option>
                                    <option value="300">300</option>
                                    <option value="400">400</option>
                                </select>
                                <p class="text-[10px] text-slate-400 mt-1">Level of detail</p>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Area (m²)</label>
                                {{-- min=1 matches ProjectController's area rule (1+ or -1 sentinel).
                                     Without it, the input accepts 0 and the create POST fails 422
                                     after the user clicks Save — confusing UX. --}}
                                <input type="number" min="1" x-model.number="draft.area"
                                       :class="draft.area !== '' && draft.area !== null && draft.area !== -1 && Number(draft.area) < 1 ? 'border-rose-400 ring-1 ring-rose-200' : 'border-slate-300'"
                                       class="w-full text-sm rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                                <p class="text-[10px] text-slate-400 mt-1">Affects R2 factor · use -1 if area doesn't apply</p>
                                <p x-show="draft.area !== '' && draft.area !== null && draft.area !== -1 && Number(draft.area) < 1"
                                   x-cloak
                                   class="text-[10px] text-rose-600 mt-1">Area must be at least 1 m² (or -1 to mark as not applicable).</p>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Sign date</label>
                                <input type="date" x-model="draft.sign_date"
                                       class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Start date</label>
                                <input type="date" x-model="draft.start_date"
                                       class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                            </div>
                        </div>
                    </section>

                    {{-- Section: Workflow template
                         A project must launch with a template applied — blank
                         workflows used to leave projects in a half-set-up state
                         (status forced to "hold", no tasks, "Start workflow"
                         clicked on an empty workflow). Templates are the only
                         supported entry point for new work, so the "No template"
                         option was removed. --}}
                    <section>
                        <div class="flex items-center justify-between mb-3">
                            <div>
                                <div class="text-[11px] uppercase tracking-widest text-slate-400 font-medium">Workflow template <span class="text-rose-500">*</span></div>
                                <p class="text-xs text-slate-500">Required — pick the template whose tasks should populate this project's workflow.</p>
                            </div>
                        </div>

                        {{-- Empty-templates fallback: if an org hasn't created any
                             templates yet, project creation simply isn't usable.
                             Surface that explicitly so the user knows where to go. --}}
                        <template x-if="templates.length === 0">
                            <div class="text-xs text-slate-500 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                                No workflow templates exist. Create one on the
                                <a class="underline text-amber-700" href="{{ route('templates.page') }}">Templates page</a>
                                first, then come back to create projects.
                            </div>
                        </template>

                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                            {{-- Template cards --}}
                            <template x-for="t in templates" :key="t.id">
                                <button @click.prevent="draft.template_id = t.id"
                                        type="button"
                                        class="relative text-left p-4 rounded-xl border-2 transition group"
                                        :class="draft.template_id === t.id
                                                  ? 'border-indigo-500 bg-indigo-50/50'
                                                  : 'border-slate-200 hover:border-slate-300'">
                                    <div class="flex items-center gap-2 mb-1">
                                        <div class="h-8 w-8 rounded-lg flex items-center justify-center text-white shadow-sm bg-gradient-to-br from-indigo-500 to-violet-500">
                                            <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 20 20"><path d="M9.05 1.243a1 1 0 011.9 0l1.658 5.103h5.367a1 1 0 01.588 1.81l-4.343 3.155 1.66 5.103a1 1 0 01-1.539 1.118L10 14.347l-4.34 3.185a1 1 0 01-1.54-1.118l1.66-5.103L1.437 8.156a1 1 0 01.588-1.81H7.39L9.05 1.243z"/></svg>
                                        </div>
                                        <div>
                                            <div class="font-semibold text-sm" x-text="t.name"></div>
                                            <div class="text-[9px] uppercase tracking-widest text-slate-400">workflow</div>
                                        </div>
                                    </div>
                                    <p class="text-[11px] text-slate-500 leading-snug line-clamp-2" x-text="t.description ?? '—'"></p>
                                    <div class="mt-2 text-[10px] uppercase tracking-wide text-slate-400">
                                        <span x-text="t.tasks_count"></span> tasks
                                    </div>
                                    <template x-if="draft.template_id === t.id">
                                        <span class="absolute top-2 right-2 h-2 w-2 rounded-full bg-indigo-500"></span>
                                    </template>
                                </button>
                            </template>
                        </div>
                    </section>

                    <div x-show="error" x-text="error" class="text-xs text-rose-600 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2"></div>
                </div>

                {{-- Modal footer --}}
                <div class="px-6 py-4 border-t border-slate-100 flex items-center justify-end gap-2 bg-slate-50/50">
                    <button @click="cancel()" class="text-sm text-slate-600 hover:text-slate-900 px-4 py-2">Cancel</button>
                    <button @click="create()" :disabled="!draft.name || !draft.client_id || !draft.template_id || saving
                                || (draft.area !== '' && draft.area !== null && draft.area !== -1 && Number(draft.area) < 1)"
                            class="text-sm font-semibold text-white bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500 hover:scale-[1.02] disabled:opacity-50 disabled:hover:scale-100 rounded-xl px-5 py-2 shadow-lg shadow-violet-500/20 transition"
                            :title="!draft.template_id ? 'Pick a workflow template above' : ''">
                        <span x-show="!saving">Create project</span>
                        <span x-show="saving" x-cloak>Creating…</span>
                    </button>
                </div>
            </div>
        </div>

        {{-- ============ Assign the first task modal ============
             When a project gets a start_date the workflow auto-starts the first
             task UNASSIGNED. project-detail is read-only and Coordination only
             shows engineer-done work, so this is the one place to pick who
             starts each unit. Opens after a start_date lands (create / inline). --}}
        <div x-show="startAssignOpen" x-cloak
             x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4 sm:p-6">
            <div @click.outside="startAssignOpen = false"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 translate-y-4 scale-95"
                 x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                 class="relative bg-white rounded-2xl shadow-2xl w-full max-w-2xl max-h-[90vh] overflow-hidden flex flex-col">

                {{-- Modal header --}}
                <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
                    <div>
                        <h2 class="text-base font-semibold tracking-tight">
                            Assign the first task — <span x-text="startAssignName"></span>
                        </h2>
                        <p class="text-xs text-slate-500 mt-0.5">Pick who starts each unit (ranked best-first by delay on that exact task type).</p>
                    </div>
                    <button @click="startAssignOpen = false" class="p-1.5 text-slate-400 hover:text-slate-700 rounded-lg hover:bg-slate-100">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                {{-- Modal body --}}
                <div class="px-6 py-5 overflow-y-auto space-y-3">
                    <div x-show="startAssignLoading" x-cloak class="text-xs text-slate-400 italic py-4 text-center">Loading…</div>
                    <template x-for="unit in startAssignUnits" :key="(unit.is_subtask ? 's' : 't') + '-' + unit.unit_id">
                        <div class="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-3 py-2 border-b border-slate-100 last:border-0">
                            <div class="sm:w-56 shrink-0 text-sm font-medium text-slate-700">
                                <span x-show="unit.is_subtask" class="text-slate-400">↳ </span>
                                <span x-text="unit.name"></span>
                            </div>
                            <select x-model="unit.assigned_to" @change="assignStartUnit(unit)"
                                    class="flex-1 text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                                <option value="">— assign (best first) —</option>
                                <template x-for="r in unit.ranked" :key="r.id">
                                    <option :value="r.id" x-text="r.name + startDelayLabel(r)"></option>
                                </template>
                            </select>
                        </div>
                    </template>
                </div>

                {{-- Modal footer --}}
                <div class="px-6 py-4 border-t border-slate-100 flex items-center justify-end gap-2 bg-slate-50/50">
                    <button @click="startAssignOpen = false"
                            class="text-sm font-semibold text-white bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500 hover:scale-[1.02] rounded-xl px-5 py-2 shadow-lg shadow-violet-500/20 transition">
                        Done
                    </button>
                </div>
            </div>
        </div>

        {{-- ============ Grid ============ --}}
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden lift-in lift-in-2">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-3 py-2.5 text-left">Project</th>
                            <th class="px-3 py-2.5 text-left">Client</th>
                            <th class="px-3 py-2.5 text-left">Status</th>
                            <th class="px-3 py-2.5 text-left">Priority</th>
                            <th class="px-3 py-2.5 text-left">LOD</th>
                            <th class="px-3 py-2.5 text-right">Area</th>
                            <th class="px-3 py-2.5 text-left">Address</th>
                            <th class="px-3 py-2.5 text-left">Sign date</th>
                            <th class="px-3 py-2.5 text-left">Start date</th>
                            <th class="px-3 py-2.5 text-left">Workflow</th>
                            <th class="px-3 py-2.5 w-24"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in rows" :key="row.id">
                            <tr class="border-t border-slate-100 hover:bg-slate-50/60" :class="row._saving && 'opacity-60'">
                                <td class="px-3 py-1.5">
                                    @if($canManageProjects)
                                    <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full font-medium focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                           x-model="row.name" @change="save(row, 'name')">
                                    @else
                                    <span class="px-1 py-0.5 -mx-1 font-medium" x-text="row.name"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    @if($canManageProjects)
                                    <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                            x-model="row.client_id"
                                            x-init="$nextTick(() => { $el.value = row.client_id })"
                                            @change="save(row, 'client_id')">
                                        <template x-for="c in clients" :key="c.id">
                                            <option :value="c.id" x-text="c.name"></option>
                                        </template>
                                    </select>
                                    @else
                                    <span class="px-1 py-0.5 -mx-1" x-text="row.client"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    @if($canManageProjects)
                                    <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                            x-model="row.status" @change="onStatus(row)">
                                        <option value="in_progress">in progress</option>
                                        <option value="waiting">waiting</option>
                                        <option value="done">done</option>
                                        <option value="declined">declined</option>
                                        <option value="hold">hold</option>
                                    </select>
                                    @else
                                    <span class="px-1 py-0.5 -mx-1" x-text="row.status?.replace('_',' ')"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    @if($canManageProjects)
                                    <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded capitalize focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                            x-model="row.priority" @change="save(row, 'priority')">
                                        <option value="standard">standard</option>
                                        <option value="priority">priority</option>
                                        <option value="critical">critical</option>
                                    </select>
                                    @else
                                    <span class="px-1 py-0.5 -mx-1 capitalize" x-text="row.priority"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    @if($canManageProjects)
                                    <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                            x-model="row.lod" @change="save(row, 'lod')">
                                        <option>200</option><option>300</option><option>400</option>
                                    </select>
                                    @else
                                    <span class="px-1 py-0.5 -mx-1" x-text="row.lod"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5 text-right">
                                    {{-- -1 is the "doesn't apply" sentinel for consultancy/advisory rows;
                                         render it as an em-dash so the cell doesn't read "Area -1". The input
                                         clamps to positive numbers — admins can set -1 via API or DB when
                                         needed. --}}
                                    <template x-if="row.area === -1">
                                        <span class="text-slate-400 italic">—</span>
                                    </template>
                                    <template x-if="row.area !== -1">
                                        @if($canManageProjects)
                                        <input type="number" min="1"
                                               class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-20 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                               x-model.number="row.area" @change="save(row, 'area')">
                                        @else
                                        <span class="px-1 py-0.5 -mx-1 tabular-nums" x-text="row.area"></span>
                                        @endif
                                    </template>
                                </td>
                                <td class="px-3 py-1.5">
                                    @if($canManageProjects)
                                    <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-36 focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                           x-model="row.address" @change="save(row, 'address')" placeholder="—">
                                    @else
                                    <span class="px-1 py-0.5 -mx-1" x-text="row.address || '—'"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    @if($canManageProjects)
                                    <input type="date" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                           x-model="row.sign_date" @change="save(row, 'sign_date')">
                                    @else
                                    <span class="px-1 py-0.5 -mx-1 tabular-nums" x-text="row.sign_date || '—'"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    @if($canManageProjects)
                                    <input type="date" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none"
                                           x-model="row.start_date" @change="save(row, 'start_date')">
                                    @else
                                    <span class="px-1 py-0.5 -mx-1 tabular-nums" x-text="row.start_date || '—'"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    <template x-if="!row.has_workflow">
                                        <a :href="`/projects-page/${row.id}`" class="text-xs px-2 py-0.5 rounded-full bg-amber-50 text-amber-700 hover:bg-amber-100">
                                            + Create workflow
                                        </a>
                                    </template>
                                    <template x-if="row.has_workflow">
                                        <div class="min-w-[140px]">
                                            <div class="flex justify-between text-[10px] text-slate-500 mb-0.5">
                                                <span x-text="row.workflow_status?.replace('_',' ')"></span>
                                                <span class="tabular-nums" x-text="`${row.tasks_done}/${row.tasks_total}`"></span>
                                            </div>
                                            <div class="h-1.5 bg-slate-100 rounded-full overflow-hidden">
                                                <div class="h-full bg-gradient-to-r from-indigo-400 to-violet-500" :style="`width: ${row.progress}%`"></div>
                                            </div>
                                        </div>
                                    </template>
                                </td>
                                <td class="px-3 py-1.5 text-right">
                                    <a :href="`/projects-page/${row.id}`" class="text-indigo-600 hover:underline text-xs mr-2">Open →</a>
                                    @if($canManageProjects)
                                    {{-- Two-stage delete: first click arms the row (shows "Confirm?")
                                         and a second click within 4s commits. Prevents Chrome's
                                         "block additional dialogs" suppression of native confirm()
                                         from silently bypassing the safety, and double-clicks can't
                                         race past the in-flight flag because the second click only
                                         takes effect once `armed` flips to true. --}}
                                    <button x-show="!row._armed && !row._deleting"
                                            @click="armDelete(row)"
                                            class="text-slate-400 hover:text-rose-600" title="Delete">
                                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                    </button>
                                    <button x-show="row._armed && !row._deleting" x-cloak
                                            @click="remove(row)"
                                            class="text-[10px] font-semibold px-2 py-0.5 rounded bg-rose-600 text-white hover:bg-rose-700"
                                            title="Click again to confirm deletion. This cascades into workflow + tasks + approvals.">
                                        Confirm delete
                                    </button>
                                    <span x-show="row._deleting" x-cloak class="text-[10px] text-slate-400 italic">deleting…</span>
                                    @endif
                                </td>
                            </tr>
                        </template>
                        <tr x-show="rows.length === 0">
                            <td colspan="11" class="py-12 text-center text-slate-400">No projects yet — click <strong>+ New Project</strong>.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
    function projectsGrid(initialRows, clients, templates) {
        const blank = () => ({
            name: '', client_id: '', status: 'in_progress',
            priority: 'standard', address: '',
            lod: '400', area: 400, sign_date: '', start_date: '',
            // Accountant uses contract_value for Phase 7 (Won Contract pct
            // auto-payments). Leave null when the deal value isn't known
            // yet — the field stays optional.
            contract_value: null,
            template_id: null,
        });
        return {
            rows: initialRows.map(r => ({ ...r, _saving: false, _statusSnapshot: r.status })),
            clients, templates,
            adding: false,
            saving: false,
            error: '',
            draft: blank(),
            // "Assign the first task" modal — opens after a start_date lands.
            startAssignOpen: false,
            startAssignName: '',
            startAssignUnits: [],
            startAssignLoading: false,
            resetDraft() { this.draft = blank(); this.error = ''; },
            cancel() { this.adding = false; this.resetDraft(); },
            csrf() { return document.querySelector('meta[name=csrf-token]').content; },

            async create() {
                this.error = '';
                this.saving = true;
                // Captured before cancel() resets the draft — if the project
                // launched with a start_date, its workflow auto-starts the
                // first task unassigned, so we follow up with the assign modal.
                const hadStartDate = !!this.draft.start_date;
                try {
                    const payload = Object.fromEntries(
                        Object.entries(this.draft)
                              .filter(([k,v]) => v !== '' && v !== null && !(k === 'template_id' && v === null))
                    );
                    const res = await fetch('/projects', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        const msg = body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'Failed to create project');
                        throw new Error(msg);
                    }
                    const fresh = await res.json();
                    const wf = fresh.workflow;
                    const tasks = wf?.tasks ?? [];
                    const done = tasks.filter(t => t.status === 'done').length;
                    this.rows.unshift({
                        id: fresh.id, name: fresh.name,
                        client_id: fresh.client_id, client: fresh.client?.name,
                        status: fresh.status, priority: fresh.priority, address: fresh.address,
                        lod: fresh.lod, area: fresh.area,
                        sign_date: fresh.sign_date?.slice(0,10),
                        start_date: fresh.start_date?.slice(0,10),
                        has_workflow:    !!wf,
                        workflow_status: wf?.status,
                        tasks_done:      done,
                        tasks_total:     tasks.length,
                        progress:        tasks.length ? Math.round(done / tasks.length * 100) : 0,
                        _saving: false,
                        _statusSnapshot: fresh.status,
                    });
                    this.cancel();
                    if (hadStartDate) this.openStartAssign(fresh.id);
                } catch (e) {
                    this.error = e.message;
                } finally {
                    this.saving = false;
                }
            },

            // Holding a project needs a reason + end date, which only the CRM
            // hold modal collects — so on the Projects page we send the user
            // there rather than firing a save that the backend would reject.
            // Every other transition (including resuming a held project) saves
            // inline.
            onStatus(row) {
                if (row.status === 'hold') {
                    row.status = row._statusSnapshot;
                    toast('To put a project on hold, use the Hold action on the CRM page — it captures a reason and end date.', 'error');
                    return;
                }
                this.save(row, 'status');
            },

            async save(row, field) {
                row._saving = true;
                try {
                    const payload = {}; payload[field] = row[field];
                    const res = await fetch(`/projects/${row.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) throw new Error('save failed');
                    // The state-machine may rewrite status (e.g. snap a
                    // workflow-less resume back to hold) — trust the response.
                    if (field === 'status') {
                        const fresh = await res.json().catch(() => null);
                        row.status = fresh?.status ?? row[field];
                        row._statusSnapshot = row.status;
                    }
                    // Setting a start_date auto-starts the workflow's first task
                    // unassigned — follow up with the assign modal so it doesn't
                    // sit ownerless.
                    if (field === 'start_date' && row.start_date) {
                        this.openStartAssign(row.project_id ?? row.id);
                    }
                } catch (e) {
                    toast(e.message, "error");
                    if (field === 'status') row.status = row._statusSnapshot; // revert dropdown
                } finally { row._saving = false; }
            },

            // ---- Assign the first task ----------------------------------
            // The backend's start-units endpoint returns the unit(s) that the
            // workflow auto-opened, each with a ranked list of eligible
            // engineers (best-first by historical delay on that TSR).
            async openStartAssign(projectId) {
                this.startAssignLoading = true;
                try {
                    const res = await fetch(`/projects/${projectId}/start-units`, {
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                    });
                    if (!res.ok) throw new Error(`Could not load assignment options (HTTP ${res.status}).`);
                    const data = await res.json();
                    if (!data.needs_assignment) return; // already assigned / nothing to do
                    this.startAssignUnits = (data.units ?? []).map(u => ({ ...u, assigned_to: '' }));
                    this.startAssignName = data.project ?? '';
                    this.startAssignOpen = true;
                } catch (e) {
                    toast(e.message, "error");
                } finally {
                    this.startAssignLoading = false;
                }
            },

            async assignStartUnit(unit) {
                const endpoint = unit.is_subtask ? `/subtasks/${unit.unit_id}` : `/tasks/${unit.unit_id}`;
                try {
                    const res = await fetch(endpoint, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ assigned_to: unit.assigned_to === '' ? null : unit.assigned_to }),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        const msg = body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : `Assign failed (HTTP ${res.status}).`);
                        throw new Error(msg);
                    }
                    // success — keep the current selection
                } catch (e) {
                    toast(e.message, "error");
                }
            },

            // Decorates each ranked engineer with their historical delay on this
            // exact task type. avg_delay is signed working-days (negative = early).
            startDelayLabel(r) {
                if (r.avg_delay === null) return ' — no history';
                const d = r.avg_delay > 0
                    ? `${r.avg_delay}d late`
                    : (r.avg_delay < 0 ? `${Math.abs(r.avg_delay)}d early` : 'on time');
                return ` — avg ${d} (${r.count})${r.count < 2 ? ' · low data' : ''}`;
            },

            // First click on the trash icon flips the row into "armed" state
            // (shows a red "Confirm delete" button). Auto-disarms after 4s
            // so an accidental arm doesn't sit there waiting for a stray
            // second click hours later.
            armDelete(row) {
                row._armed = true;
                if (row._armTimer) clearTimeout(row._armTimer);
                row._armTimer = setTimeout(() => { row._armed = false; }, 4000);
            },

            async remove(row) {
                // Guard against rapid second clicks while the network call is
                // mid-flight — without this, two quick taps on the confirm
                // button fire two DELETE requests against the same row id.
                if (row._deleting) return;
                row._deleting = true;
                row._armed = false;
                if (row._armTimer) clearTimeout(row._armTimer);
                try {
                    const res = await fetch(`/projects/${row.id}`, {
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
