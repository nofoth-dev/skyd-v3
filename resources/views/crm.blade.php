@php
    use App\Models\client as ClientModel;
    use App\Models\Project;
    use App\Models\WorkflowTask;
    use App\Models\WorkflowTemplate;

    // Mirror the controller gates: admin/PM may create projects, and
    // admin/PM may create clients.
    $canManageProjects = auth()->user()?->canManageProjects() ?? false;
    $canManageClients  = auth()->user()?->hasRole('admin', 'pm') ?? false;

    // Templates are required at project creation (the backend now rejects
    // blank workflows). Loaded here so the inline "+ Project" form can
    // surface them as a required dropdown.
    $templateOptions = WorkflowTemplate::where('is_active', true)
        ->withCount('tasks')
        ->orderBy('name')
        ->get()
        ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'tasks_count' => $t->tasks_count])
        ->values();

    // One row per project; if a client has no projects, one row with empty project fields.
    //
    // Light eager-load: clients + projects + the workflow shell only.
    // Task aggregates (done / total / max delay) come from a single raw
    // GROUP BY query keyed by project_id below — cheaper than pulling
    // every task row just to count them and find the max delay.
    $clients = ClientModel::with(['projects.workflow:id,project_id,status'])
        ->orderBy('name')
        ->get();

    $projectTaskStats = \App\Models\WorkflowTask::query()
        ->join('workflows', 'workflows.id', '=', 'workflow_tasks.workflow_id')
        ->selectRaw('workflows.project_id as pid, count(*) as total, '
            . "sum(case when workflow_tasks.status = 'done' then 1 else 0 end) as done, "
            . 'max(workflow_tasks.delay_working_days) as max_delay')
        ->groupBy('workflows.project_id')
        ->get()
        ->keyBy('pid');

    $rows = collect();
    $i = 0;

    foreach ($clients as $c) {
        if ($c->projects->isEmpty()) {
            $rows->push([
                'i' => ++$i,
                'client_id'         => $c->id,
                'client_name'       => $c->name,
                'client_email'      => $c->email,
                'client_phone'      => $c->phone,
                'project_id'        => null,
                'project_name'      => null,
                'project_status'    => null,
                'project_priority'  => null,
                'project_address'   => null,
                'hold_reason'       => null,
                'hold_until'        => null,
                'lod'               => null,
                'area'              => null,
                'sign_date'         => null,
                'start_date'        => null,
                'has_workflow'      => false,
                'workflow_status'   => null,
                'tasks_done'        => 0,
                'tasks_total'       => 0,
                'progress'          => 0,
                'delay_max'         => null,
            ]);
            continue;
        }

        foreach ($c->projects->sortByDesc('created_at') as $p) {
            $stats    = $projectTaskStats->get($p->id);
            $done     = (int) ($stats->done ?? 0);
            $total    = (int) ($stats->total ?? 0);
            $maxDelay = $stats?->max_delay;
            $rows->push([
                'i'                 => ++$i,
                'client_id'         => $c->id,
                'client_name'       => $c->name,
                'client_email'      => $c->email,
                'client_phone'      => $c->phone,
                'project_id'        => $p->id,
                'project_name'      => $p->name,
                'project_status'    => $p->status,
                'project_priority'  => $p->priority,
                'project_address'   => $p->address,
                'hold_reason'       => $p->hold_reason,
                'hold_until'        => optional($p->hold_until)->format('Y-m-d'),
                'lod'               => $p->lod,
                'area'              => $p->area,
                'sign_date'         => optional($p->sign_date)->format('Y-m-d'),
                'start_date'        => optional($p->start_date)->format('Y-m-d'),
                'has_workflow'      => (bool) $p->workflow,
                'workflow_status'   => $p->workflow?->status,
                'tasks_done'        => $done,
                'tasks_total'       => $total,
                'progress'          => $total > 0 ? (int) round($done / $total * 100) : 0,
                'delay_max'         => $maxDelay,
            ]);
        }
    }

    $clientOptions = $clients->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values();
@endphp

<x-layout heading="CRM" subheading="Client × Project × Workflow · {{ $rows->count() }} rows · one row per project">

    <div x-data="crmGrid({{ Js::from($rows) }}, {{ Js::from($clientOptions) }}, {{ Js::from($templateOptions) }})" class="space-y-5">

        <x-page-hero
            eyebrow="Master view"
            title='Every <span class="text-gradient">client</span>, every project, in one row.'
            subtitle="Edit anything inline. Coloured bands show what each cell belongs to — client info, project details, workflow progress."
            tone="indigo">
            <div class="flex items-center gap-2">
                <input type="search" placeholder="Search rows…" x-model="filter"
                       class="text-sm bg-white/10 border-0 placeholder-slate-300 text-white rounded-xl px-3 py-2 focus:bg-white/20 focus:ring-2 focus:ring-white/40 transition w-48">
                @if($canManageProjects)
                <button @click="addingProject = true"
                        class="inline-flex items-center gap-1.5 text-sm font-semibold rounded-xl bg-white text-slate-900 hover:scale-[1.03] active:scale-100 transition px-4 py-2 shadow-lg">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m-8-8h16"/></svg>
                    Project
                </button>
                @endif
                @if($canManageClients)
                <button @click="addingClient = true"
                        class="inline-flex items-center gap-1.5 text-sm font-medium rounded-xl bg-white/10 hover:bg-white/20 backdrop-blur text-white px-4 py-2 transition">
                    Client
                </button>
                @endif
            </div>
        </x-page-hero>

        {{-- New client form. Every field gets an explicit label above the
             control (not just a placeholder) so the form is readable when
             the user has typed something into it and the placeholder is
             gone, and so screen readers announce each field. --}}
        <div x-show="addingClient" x-cloak x-transition
             class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm">
            <div class="mb-4">
                <h3 class="text-sm font-semibold tracking-tight text-slate-800">New client</h3>
                <p class="text-xs text-slate-500 mt-0.5">Required fields are marked with <span class="text-rose-500">*</span>.</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Name <span class="text-rose-500">*</span></span>
                    <input x-model="clientDraft.name" placeholder="e.g. Acme Holdings"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400 focus:outline-none transition">
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Email</span>
                    <input type="email" x-model="clientDraft.email" placeholder="ops@example.com"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400 focus:outline-none transition">
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Phone</span>
                    <input x-model="clientDraft.phone" placeholder="+20 100 …"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400 focus:outline-none transition">
                </label>
            </div>
            <p class="mt-2 text-[11px] text-slate-400">Priority &amp; site address are set per project, not on the client.</p>
            <div class="mt-4 flex items-center gap-2 justify-end">
                <button @click="addingClient = false" class="text-sm text-slate-500 hover:text-slate-700 px-4 py-2">Cancel</button>
                <button @click="createClient()" :disabled="!clientDraft.name"
                        class="text-sm font-medium text-white bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 rounded-lg px-4 py-2 transition">
                    Save client
                </button>
            </div>
            <div x-show="error" x-text="error" class="mt-2 text-xs text-rose-600"></div>
        </div>

        {{-- New project form. Mirrors the new-client form's labelling for
             consistency: label-above-control, required-marker on Project /
             Client / Template, placeholders as hints only. --}}
        <div x-show="addingProject" x-cloak x-transition
             class="bg-white border border-slate-200 rounded-2xl p-5 shadow-sm">
            <div class="mb-4">
                <h3 class="text-sm font-semibold tracking-tight text-slate-800">New project</h3>
                <p class="text-xs text-slate-500 mt-0.5">Required fields are marked with <span class="text-rose-500">*</span>. Workflow template is mandatory — blank workflows aren't supported.</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-6 gap-3">
                <label class="block md:col-span-2">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Client <span class="text-rose-500">*</span></span>
                    <select x-model="projectDraft.client_id"
                            class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                        <option value="">— pick a client —</option>
                        <template x-for="c in clientOptions" :key="c.id">
                            <option :value="c.id" x-text="c.name"></option>
                        </template>
                    </select>
                </label>
                <label class="block md:col-span-2">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Project name <span class="text-rose-500">*</span></span>
                    <input x-model="projectDraft.name" placeholder="e.g. Acme HQ — Tower A"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1" title="Level of detail">LOD</span>
                    <select x-model="projectDraft.lod"
                            class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                        <option value="200">LOD 200</option>
                        <option value="300">LOD 300</option>
                        <option value="400">LOD 400</option>
                    </select>
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1" title="Built-up area in m². Use -1 for advisory projects (set via DB).">Area (m²)</span>
                    <input type="number" min="1" x-model.number="projectDraft.area"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 text-right tabular-nums focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1" title="R4 — compresses client-promised hours: standard 100% · priority 80% · critical 65%.">Priority</span>
                    <select x-model="projectDraft.priority"
                            class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                        <option value="standard">standard</option>
                        <option value="priority">priority</option>
                        <option value="critical">critical</option>
                    </select>
                </label>
                <label class="block md:col-span-2">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Site address</span>
                    <input x-model="projectDraft.address" placeholder="e.g. Al Khuwair, Muscat"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Sign date</span>
                    <input type="date" x-model="projectDraft.sign_date"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Start date</span>
                    <input type="date" x-model="projectDraft.start_date"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                </label>
                <label class="block md:col-span-2">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Status</span>
                    <select x-model="projectDraft.status"
                            class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                        <option value="in_progress">in progress</option>
                        <option value="waiting">waiting</option>
                        <option value="done">done</option>
                        <option value="declined">declined</option>
                    </select>
                    <span class="block text-[10px] text-slate-400 mt-1">Pause a project via <em>Hold</em> from the grid — that captures a reason and end date.</span>
                </label>
                <label class="block md:col-span-2">
                    <span class="block text-xs font-medium text-slate-600 mb-1">
                        Workflow template <span class="text-rose-500">*</span>
                    </span>
                    <select x-model.number="projectDraft.template_id"
                            class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                        <option :value="null">— pick a template —</option>
                        <template x-for="t in templateOptions" :key="t.id">
                            <option :value="t.id" x-text="`${t.name} (${t.tasks_count} tasks)`"></option>
                        </template>
                    </select>
                </label>
            </div>
            <template x-if="templateOptions.length === 0">
                <div class="mt-3 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                    No workflow templates exist. Create one on the
                    <a class="underline" href="{{ route('templates.page') }}">Templates page</a>
                    before adding projects.
                </div>
            </template>
            <div class="mt-4 flex items-center gap-2 justify-end">
                <button @click="addingProject = false" class="text-sm text-slate-500 hover:text-slate-700 px-4 py-2">Cancel</button>
                <button @click="createProject()" :disabled="!projectDraft.client_id || !projectDraft.name || !projectDraft.template_id"
                        class="text-sm font-medium text-white bg-sky-500 hover:bg-sky-600 disabled:opacity-50 rounded-lg px-4 py-2 transition"
                        :title="!projectDraft.template_id ? 'Pick a workflow template' : ''">
                    Save project
                </button>
            </div>
            <div x-show="error" x-text="error" class="mt-2 text-xs text-rose-600"></div>
        </div>

        {{-- Hold modal — captures the reason + end date whenever a project is
             moved to `hold` from the grid. Cancelling reverts the dropdown to
             the project's previous status. --}}
        <div x-show="showHoldModal" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 px-4"
             @keydown.escape.window="cancelHold()">
            <div class="bg-white rounded-2xl shadow-xl w-full max-w-md p-5" @click.outside="cancelHold()">
                <div class="mb-4">
                    <h3 class="text-sm font-semibold tracking-tight text-slate-800">Put project on hold</h3>
                    <p class="text-xs text-slate-500 mt-0.5">
                        <span class="font-medium" x-text="holdTarget?.project_name"></span> —
                        all open tasks are locked (their state is kept) until you resume it.
                    </p>
                </div>
                <label class="block mb-3">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Reason <span class="text-rose-500">*</span></span>
                    <textarea x-model="holdDraft.reason" rows="3" placeholder="e.g. Awaiting municipality response on the permit"
                              class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-amber-400 focus:border-amber-400 focus:outline-none transition"></textarea>
                </label>
                <label class="block">
                    <span class="block text-xs font-medium text-slate-600 mb-1">Hold until <span class="text-rose-500">*</span></span>
                    <input type="date" x-model="holdDraft.until" :min="tomorrow()"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-amber-400 focus:border-amber-400 focus:outline-none transition">
                    <span class="block text-[10px] text-slate-400 mt-1">When this date passes, admins &amp; PMs are notified to resume or re-hold.</span>
                </label>
                <div x-show="holdError" x-text="holdError" class="mt-2 text-xs text-rose-600"></div>
                <div class="mt-4 flex items-center gap-2 justify-end">
                    <button @click="cancelHold()" class="text-sm text-slate-500 hover:text-slate-700 px-4 py-2">Cancel</button>
                    <button @click="confirmHold()" :disabled="!holdDraft.reason || !holdDraft.until || holdTarget?._saving"
                            class="text-sm font-medium text-white bg-amber-500 hover:bg-amber-600 disabled:opacity-50 rounded-lg px-4 py-2 transition">
                        Hold project
                    </button>
                </div>
            </div>
        </div>

        {{-- "Assign the first task" modal — opened after a start_date lands on
             a project. The workflow auto-starts the first task UNASSIGNED, and
             project-detail is read-only, so this is the only place to give it
             an owner. Candidates are ranked best-first by historical delay on
             that exact task type. Each select auto-saves on change. --}}
        <div x-show="startAssignOpen" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 px-4"
             @keydown.escape.window="closeStartAssign()">
            <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg p-5" @click.outside="closeStartAssign()">
                <div class="mb-4">
                    <h3 class="text-sm font-semibold tracking-tight text-slate-800">
                        Assign the first task — <span class="font-bold" x-text="startAssignProject"></span>
                    </h3>
                    <p class="text-xs text-slate-500 mt-0.5">
                        Pick who starts each unit (ranked best-first by delay on that exact task type).
                    </p>
                </div>

                <div class="space-y-3 max-h-[60vh] overflow-y-auto -mx-1 px-1">
                    <template x-for="unit in startAssignUnits" :key="`${unit.is_subtask ? 's' : 't'}-${unit.unit_id}`">
                        <div class="rounded-xl border border-slate-200 p-3">
                            <div class="flex items-center justify-between mb-1.5">
                                <span class="text-sm font-medium text-slate-800">
                                    <template x-if="unit.is_subtask"><span class="text-indigo-400 mr-1">↳</span></template>
                                    <span x-text="unit.name"></span>
                                </span>
                                <template x-if="unit._saved">
                                    <span class="text-[11px] text-emerald-600 inline-flex items-center gap-0.5">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                        saved
                                    </span>
                                </template>
                            </div>
                            <select x-model="unit.assigned_to" @change="assignStartUnit(unit)"
                                    class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-sky-400 focus:border-sky-400 focus:outline-none transition">
                                <option value="">— assign (best first) —</option>
                                <template x-for="r in unit.ranked" :key="r.id">
                                    <option :value="r.id" x-text="r.name + startDelayLabel(r)"></option>
                                </template>
                            </select>
                        </div>
                    </template>
                    <template x-if="startAssignUnits.length === 0">
                        <p class="text-xs text-slate-400 text-center py-4">Nothing to assign.</p>
                    </template>
                </div>

                <div class="mt-4 flex items-center justify-end">
                    <button @click="closeStartAssign()"
                            class="text-sm font-medium text-white bg-sky-500 hover:bg-sky-600 rounded-lg px-4 py-2 transition">
                        Done
                    </button>
                </div>
            </div>
        </div>

        {{-- The grid --}}
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden lift-in lift-in-2">
            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead class="bg-slate-50 text-slate-600 sticky top-0 z-10">
                        <tr class="border-b border-slate-200">
                            <th class="px-2 py-2 text-left w-8">#</th>
                            {{-- Client block --}}
                            <th class="px-2 py-2 text-left bg-indigo-50/50">Client</th>
                            <th class="px-2 py-2 text-left bg-indigo-50/50">Email</th>
                            <th class="px-2 py-2 text-left bg-indigo-50/50">Phone</th>
                            {{-- Project block --}}
                            <th class="px-2 py-2 text-left bg-sky-50/50">Project</th>
                            <th class="px-2 py-2 text-left bg-sky-50/50" title="Project priority — R4 factor: standard 100% · priority 80% · critical 65%.">Priority</th>
                            <th class="px-2 py-2 text-left bg-sky-50/50">Status</th>
                            <th class="px-2 py-2 text-left bg-sky-50/50">LOD</th>
                            <th class="px-2 py-2 text-right bg-sky-50/50">Area</th>
                            <th class="px-2 py-2 text-left bg-sky-50/50">Address</th>
                            <th class="px-2 py-2 text-left bg-sky-50/50">Signed</th>
                            <th class="px-2 py-2 text-left bg-sky-50/50">Start</th>
                            {{-- Workflow block --}}
                            <th class="px-2 py-2 text-left bg-emerald-50/50">Workflow</th>
                            <th class="px-2 py-2 text-left bg-emerald-50/50 w-44">Progress</th>
                            <th class="px-2 py-2 text-right bg-emerald-50/50">Max delay</th>
                            <th class="px-2 py-2 w-16"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(row, idx) in filteredRows" :key="`${row.client_id}-${row.project_id ?? 'none'}-${idx}`">
                            <tr class="border-b border-slate-100 hover:bg-slate-50/40"
                                :class="row._saving && 'opacity-60'">
                                <td class="px-2 py-1.5 text-slate-400 tabular-nums" x-text="row.i"></td>

                                {{-- Client cells (editable for admin/PM, read-only otherwise) --}}
                                <td class="px-2 py-1.5 bg-indigo-50/20">
                                    @if($canManageClients)
                                    <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-32 font-medium focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                           x-model="row.client_name" @change="saveClient(row, 'name', row.client_name)">
                                    @else
                                    <span class="px-1 py-0.5 -mx-1 font-medium" x-text="row.client_name"></span>
                                    @endif
                                </td>
                                <td class="px-2 py-1.5 bg-indigo-50/20">
                                    @if($canManageClients)
                                    <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-40 focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                           x-model="row.client_email" @change="saveClient(row, 'email', row.client_email)">
                                    @else
                                    <span class="px-1 py-0.5 -mx-1" x-text="row.client_email"></span>
                                    @endif
                                </td>
                                <td class="px-2 py-1.5 bg-indigo-50/20">
                                    @if($canManageClients)
                                    <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-28 focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                           x-model="row.client_phone" @change="saveClient(row, 'phone', row.client_phone)">
                                    @else
                                    <span class="px-1 py-0.5 -mx-1" x-text="row.client_phone"></span>
                                    @endif
                                </td>
                                {{-- Project cells (editable if project_id and user is admin/PM; otherwise placeholder/text) --}}
                                <template x-if="row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20">
                                        @if($canManageProjects)
                                        <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-40 font-medium focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                               x-model="row.project_name" @change="saveProject(row, 'name', row.project_name)">
                                        @else
                                        <span class="px-1 py-0.5 -mx-1 font-medium" x-text="row.project_name"></span>
                                        @endif
                                    </td>
                                </template>
                                <template x-if="!row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20" colspan="8">
                                        @if($canManageProjects)
                                        <button @click="prefillNewProject(row.client_id)"
                                                class="text-[10px] px-2 py-0.5 rounded-full bg-amber-50 text-amber-700 hover:bg-amber-100">
                                            + Add project for this client
                                        </button>
                                        @else
                                        <span class="text-[10px] text-slate-400">No projects yet.</span>
                                        @endif
                                    </td>
                                </template>

                                <template x-if="row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20">
                                        @if($canManageProjects)
                                        <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded capitalize focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                                x-model="row.project_priority" @change="saveProject(row, 'priority', row.project_priority)">
                                            <option value="standard">standard</option>
                                            <option value="priority">priority</option>
                                            <option value="critical">critical</option>
                                        </select>
                                        @else
                                        <span class="px-1 py-0.5 -mx-1 capitalize" x-text="row.project_priority"></span>
                                        @endif
                                    </td>
                                </template>
                                <template x-if="row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20">
                                        @if($canManageProjects)
                                        <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                                x-model="row.project_status" @change="onStatusChange(row)">
                                            <option value="in_progress">in progress</option>
                                            <option value="waiting">waiting</option>
                                            <option value="done">done</option>
                                            <option value="declined">declined</option>
                                            <option value="hold">hold</option>
                                        </select>
                                        @else
                                        <span class="px-1 py-0.5 -mx-1" x-text="row.project_status?.replace('_',' ')"></span>
                                        @endif
                                        {{-- Hold detail: reason on hover, end date inline, and an
                                             "edit" affordance to extend / re-hold (the dropdown can't
                                             re-fire when 'hold' is already selected). --}}
                                        <template x-if="row.project_status === 'hold'">
                                            <div class="mt-0.5 flex items-center gap-1.5 text-[10px] text-amber-700">
                                                <span :title="row.hold_reason || ''">
                                                    ⏸ <template x-if="row.hold_until">until <span x-text="row.hold_until" class="tabular-nums"></span></template>
                                                </span>
                                                <button @click="openHold(row)" class="underline hover:text-amber-900">edit</button>
                                            </div>
                                        </template>
                                    </td>
                                </template>
                                <template x-if="row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20">
                                        @if($canManageProjects)
                                        <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                                x-model="row.lod" @change="saveProject(row, 'lod', row.lod)">
                                            <option>200</option><option>300</option><option>400</option>
                                        </select>
                                        @else
                                        <span class="px-1 py-0.5 -mx-1" x-text="row.lod"></span>
                                        @endif
                                    </td>
                                </template>
                                <template x-if="row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20 text-right">
                                        <template x-if="row.area === -1">
                                            <span class="text-slate-400 italic text-xs">—</span>
                                        </template>
                                        <template x-if="row.area !== -1">
                                            @if($canManageProjects)
                                            <input type="number" min="1" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-16 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                                   x-model.number="row.area" @change="saveProject(row, 'area', row.area)">
                                            @else
                                            <span class="px-1 py-0.5 -mx-1 tabular-nums" x-text="row.area"></span>
                                            @endif
                                        </template>
                                    </td>
                                </template>
                                <template x-if="row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20">
                                        @if($canManageProjects)
                                        <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-28 focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                               x-model="row.project_address" @change="saveProject(row, 'address', row.project_address)" placeholder="—">
                                        @else
                                        <span class="px-1 py-0.5 -mx-1" x-text="row.project_address || '—'"></span>
                                        @endif
                                    </td>
                                </template>
                                <template x-if="row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20">
                                        @if($canManageProjects)
                                        <input type="date" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                               x-model="row.sign_date" @change="saveProject(row, 'sign_date', row.sign_date)">
                                        @else
                                        <span class="px-1 py-0.5 -mx-1 tabular-nums" x-text="row.sign_date || '—'"></span>
                                        @endif
                                    </td>
                                </template>
                                <template x-if="row.project_id">
                                    <td class="px-2 py-1.5 bg-sky-50/20">
                                        @if($canManageProjects)
                                        <input type="date" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                               x-model="row.start_date" @change="saveProject(row, 'start_date', row.start_date)">
                                        @else
                                        <span class="px-1 py-0.5 -mx-1 tabular-nums" x-text="row.start_date || '—'"></span>
                                        @endif
                                    </td>
                                </template>

                                {{-- Workflow cells (read-only display) --}}
                                <td class="px-2 py-1.5 bg-emerald-50/20">
                                    <template x-if="row.has_workflow">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide bg-emerald-100 text-emerald-700"
                                              x-text="row.workflow_status?.replace('_',' ')"></span>
                                    </template>
                                    <template x-if="row.project_id && !row.has_workflow">
                                        <a :href="`/projects-page/${row.project_id}`"
                                           class="text-[10px] px-2 py-0.5 rounded-full bg-amber-50 text-amber-700 hover:bg-amber-100">
                                            + Create workflow
                                        </a>
                                    </template>
                                    <template x-if="!row.project_id">
                                        <span class="text-slate-300">—</span>
                                    </template>
                                </td>
                                <td class="px-2 py-1.5 bg-emerald-50/20">
                                    <template x-if="row.has_workflow">
                                        <div>
                                            <div class="flex justify-between text-[10px] text-slate-500 mb-0.5">
                                                <span class="tabular-nums" x-text="`${row.tasks_done}/${row.tasks_total}`"></span>
                                                <span class="tabular-nums" x-text="row.progress + '%'"></span>
                                            </div>
                                            <div class="h-1.5 bg-slate-100 rounded-full overflow-hidden">
                                                <div class="h-full bg-gradient-to-r from-sky-400 to-indigo-500" :style="`width: ${row.progress}%`"></div>
                                            </div>
                                        </div>
                                    </template>
                                </td>
                                <td class="px-2 py-1.5 bg-emerald-50/20 text-right">
                                    <template x-if="row.delay_max !== null">
                                        <span class="px-2 py-0.5 rounded-full text-[10px]"
                                              :class="row.delay_max > 0 ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700'">
                                            <span x-text="(row.delay_max > 0 ? '+' : '') + row.delay_max + 'd'"></span>
                                        </span>
                                    </template>
                                    <span x-show="row.delay_max === null" class="text-slate-300">—</span>
                                </td>
                                <td class="px-2 py-1.5 text-right">
                                    <template x-if="row.project_id">
                                        <a :href="`/projects-page/${row.project_id}`" class="text-sky-600 hover:underline text-[11px]">Open →</a>
                                    </template>
                                </td>
                            </tr>
                        </template>
                        <tr x-show="filteredRows.length === 0">
                            <td colspan="16" class="py-12 text-center text-slate-400">No matching rows.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="px-4 py-2.5 bg-slate-50 border-t border-slate-200 text-[11px] text-slate-500 flex justify-between">
                <div>
                    <span class="inline-block mr-3"><span class="inline-block w-2 h-2 bg-indigo-200 rounded mr-1 align-middle"></span> Client</span>
                    <span class="inline-block mr-3"><span class="inline-block w-2 h-2 bg-sky-200 rounded mr-1 align-middle"></span> Project</span>
                    <span class="inline-block"><span class="inline-block w-2 h-2 bg-emerald-200 rounded mr-1 align-middle"></span> Workflow</span>
                </div>
                <div><span x-text="filteredRows.length"></span> / <span x-text="rows.length"></span> rows</div>
            </div>
        </div>
    </div>

    <script>
    function crmGrid(initialRows, clientOptions, templateOptions) {
        return {
            // _statusSnapshot tracks the last persisted status so the hold flow
            // can revert the dropdown if the modal is cancelled.
            rows: initialRows.map(r => ({ ...r, _saving: false, _statusSnapshot: r.project_status })),
            clientOptions,
            templateOptions,
            filter: '',
            addingClient: false,
            addingProject: false,
            error: '',
            // Hold modal state.
            showHoldModal: false,
            holdTarget: null,
            holdDraft: { reason: '', until: '' },
            holdError: '',
            // "Assign the first task" modal state. Opened after a start_date
            // lands on a project (create or inline edit) — the workflow
            // auto-starts the first task UNASSIGNED, and this is the only place
            // to give it an owner.
            startAssignOpen: false,
            startAssignProject: '',
            startAssignUnits: [],
            startAssignLoading: false,
            clientDraft: { name: '', email: '', phone: '' },
            // template_id is required at create time — initialized to null
            // so the Save button stays disabled until the user picks one.
            projectDraft: { client_id: '', name: '', status: 'in_progress', priority: 'standard', address: '', lod: '400', area: 400, sign_date: '', start_date: '', template_id: null },

            get filteredRows() {
                if (!this.filter.trim()) return this.rows;
                const q = this.filter.toLowerCase();
                return this.rows.filter(r =>
                    (r.client_name ?? '').toLowerCase().includes(q) ||
                    (r.project_name ?? '').toLowerCase().includes(q) ||
                    (r.project_priority ?? '').toLowerCase().includes(q) ||
                    (r.project_address ?? '').toLowerCase().includes(q) ||
                    (r.project_status ?? '').toLowerCase().includes(q)
                );
            },

            csrf() { return document.querySelector('meta[name=csrf-token]').content; },

            prefillNewProject(clientId) {
                this.projectDraft.client_id = clientId;
                this.addingProject = true;
            },

            async saveClient(row, field, value) {
                row._saving = true;
                try {
                    const payload = {}; payload[field] = value;
                    const res = await fetch(`/clients/${row.client_id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) throw new Error('save failed');
                    // Propagate to every row of the same client
                    this.rows.forEach(r => {
                        if (r.client_id === row.client_id) r[`client_${field}`] = value;
                    });
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },

            // Re-sync a row from the project JSON the PATCH returns. The
            // server's state-machine can override the value we sent (e.g. a
            // workflow-less project resumed to in_progress is snapped back to
            // hold), so the authoritative status is whatever comes back.
            hydrateRow(row, fresh) {
                if (!fresh) return;
                row.project_status = fresh.status;
                row._statusSnapshot = fresh.status;
                row.hold_reason = fresh.hold_reason ?? null;
                row.hold_until = fresh.hold_until ? String(fresh.hold_until).slice(0, 10) : null;
            },

            async saveProject(row, field, value) {
                if (!row.project_id) return;
                row._saving = true;
                try {
                    const payload = {}; payload[field] = value;
                    const res = await fetch(`/projects/${row.project_id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) throw new Error('save failed');
                    // A status change (incl. resume) can be rewritten server-side
                    // and clears hold metadata — trust the returned project.
                    if (field === 'status') this.hydrateRow(row, await res.json().catch(() => null));
                    // Setting a start_date auto-starts the workflow's first task
                    // UNASSIGNED — pop the assign modal so it gets an owner.
                    if (field === 'start_date' && value) this.openStartAssign(row.project_id);
                } catch (e) {
                    toast(e.message, "error");
                    if (field === 'status') row.project_status = row._statusSnapshot; // revert dropdown
                } finally { row._saving = false; }
            },

            // Min selectable hold-until date — tomorrow in Muscat time, to
            // match the backend's `after:today` (evaluated in Asia/Muscat).
            // Computing in UTC would let an early-morning Muscat user pick a
            // date the server then rejects.
            tomorrow() {
                const d = new Date(); d.setDate(d.getDate() + 1);
                return d.toLocaleDateString('en-CA', { timeZone: 'Asia/Muscat' });
            },

            // Open the hold modal pre-filled — used both when the dropdown is
            // switched to 'hold' and by the "edit" affordance on an already-
            // held row (so a hold can be extended / re-held after it expires).
            openHold(row) {
                this.holdTarget = row;
                this.holdDraft = { reason: row.hold_reason || '', until: row.hold_until || '' };
                this.holdError = '';
                this.showHoldModal = true;
            },

            // Status dropdown changed. Moving *to* hold pops the modal to
            // capture reason + deadline; every other transition (including
            // resuming a held project) saves and re-syncs from the response.
            async onStatusChange(row) {
                if (row.project_status === 'hold') {
                    this.openHold(row);
                    return;
                }
                await this.saveProject(row, 'status', row.project_status);
            },

            cancelHold() {
                if (!this.showHoldModal) return;
                // Revert the dropdown to the last persisted status.
                if (this.holdTarget) this.holdTarget.project_status = this.holdTarget._statusSnapshot;
                this.showHoldModal = false;
                this.holdTarget = null;
                this.holdError = '';
            },

            async confirmHold() {
                const row = this.holdTarget;
                if (!row || row._saving || !this.holdDraft.reason || !this.holdDraft.until) return;
                this.holdError = '';
                row._saving = true;
                try {
                    const res = await fetch(`/projects/${row.project_id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ status: 'hold', hold_reason: this.holdDraft.reason, hold_until: this.holdDraft.until }),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'Could not hold the project.'));
                    }
                    this.hydrateRow(row, await res.json().catch(() => null));
                    this.showHoldModal = false;
                    this.holdTarget = null;
                } catch (e) {
                    this.holdError = e.message;
                } finally { row._saving = false; }
            },

            async createClient() {
                this.error = '';
                try {
                    const res = await fetch('/clients', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(this.clientDraft),
                    });
                    if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'failed');
                    location.reload();
                } catch (e) { this.error = e.message; }
            },

            async createProject() {
                this.error = '';
                try {
                    const hadStart = !!this.projectDraft.start_date;
                    const payload = Object.fromEntries(Object.entries(this.projectDraft).filter(([,v]) => v !== '' && v !== null));
                    const res = await fetch('/projects', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    const created = await res.json().catch(() => ({}));
                    if (!res.ok) throw new Error(created.message || 'failed');
                    // If the project was created with a start_date its workflow
                    // auto-started the first task UNASSIGNED — open the assign
                    // modal (which reloads on close) instead of reloading now,
                    // so the manager can give that first task an owner.
                    const newId = created.id ?? created.project?.id;
                    if (hadStart && newId) {
                        this.addingProject = false;
                        await this.openStartAssign(newId);
                        // openStartAssign no-ops (no modal) when nothing needs
                        // assignment — reload so the new project shows up.
                        if (!this.startAssignOpen) location.reload();
                        return;
                    }
                    location.reload();
                } catch (e) { this.error = e.message; }
            },

            // ── "Assign the first task" modal ────────────────────────────────
            // Fetch the start-units for a project. If the backend says nothing
            // needs assignment, do nothing (don't open). Otherwise seed each
            // unit with an empty selection and open the modal.
            async openStartAssign(projectId) {
                this.startAssignLoading = true;
                try {
                    const res = await fetch(`/projects/${projectId}/start-units`, {
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                    });
                    if (!res.ok) throw new Error('Could not load tasks to assign.');
                    const data = await res.json();
                    if (!data.needs_assignment) return;
                    this.startAssignProject = data.project ?? '';
                    this.startAssignUnits = (data.units ?? []).map(u => ({ ...u, assigned_to: '', _saved: false }));
                    this.startAssignOpen = true;
                } catch (e) {
                    toast(e.message, "error");
                } finally {
                    this.startAssignLoading = false;
                }
            },

            // Human label for a candidate's delay history on this exact task type.
            startDelayLabel(r) {
                if (r.avg_delay === null) return ' — no history';
                const d = r.avg_delay;
                const phrase = d > 0 ? `${d}d late` : (d < 0 ? `${Math.abs(d)}d early` : 'on time');
                return ` — avg ${phrase} (${r.count})${r.count < 2 ? ' · low data' : ''}`;
            },

            // Persist one unit's assignment. Routes to /tasks or /subtasks based
            // on is_subtask; '' means unassign (null).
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
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'Could not assign.'));
                    }
                    unit._saved = true;
                } catch (e) {
                    toast(e.message, "error");
                }
            },

            closeStartAssign() {
                this.startAssignOpen = false;
                this.startAssignUnits = [];
                this.startAssignProject = '';
            },
        };
    }
    </script>
</x-layout>
