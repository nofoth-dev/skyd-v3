@php
    use App\Models\AdHocTask;
    use App\Models\WorkflowTask;
    use App\Models\Subtask;
    use App\Models\User;
    use App\Services\FactorCalculator;
    use App\Services\TaskScheduler;

    $me = auth()->user();
    $isAdmin              = $me?->hasRole('admin') ?? false;
    // Picker access: admin/PM see the full roster; the freelancer lead
    // also gets a picker but their list is restricted to freelancers + self
    // (their supervisory scope). Accountant/BD still see the full roster
    // so they can pivot to anyone's queue for context.
    $isFreelancerLeadOnly = $me?->hasRole('freelancer_lead')
        && ! $me->hasRole('admin', 'pm', 'accountant', 'business developer');
    $canPickEmployee      = $me?->hasRole('admin', 'pm', 'accountant', 'business developer', 'freelancer_lead');
    $canEditCaseDirectly  = $me?->hasRole('admin', 'pm');
    $canReorder           = $me?->hasRole('admin', 'pm');

    $scheduler = TaskScheduler::fromConfig();
    $factor    = app(FactorCalculator::class);

    $assignees = $canPickEmployee
        ? ($isFreelancerLeadOnly
            // Freelancer lead's picker is scoped to the people they supervise
            // (freelancers, primary OR secondary) plus themselves so they can
            // dip back to their own engineering queue. They don't see admin
            // / pm / engineer / accountant / BD queues.
            ? User::where(function ($q) use ($me) {
                  $q->where('role', 'freelancer')
                    ->orWhereHas('secondaryRoles', fn ($r) => $r->where('role', 'freelancer'))
                    ->orWhere('id', $me->id);
              })->orderBy('name')->get(['id', 'name', 'role'])
            : User::orderBy('name')->get(['id', 'name', 'role']))
        : collect([$me])->filter();

    // The request param `?user=` accepts a user id OR the literal "all".
    // Admins default to "all" because they don't own a personal queue.
    $userParam = request('user', $isAdmin ? 'all' : (string) $me?->id);
    $showAll   = $canPickEmployee && $userParam === 'all';
    $selectedUserId = $showAll ? null : (int) $userParam;

    // Out-of-scope guard for the freelancer lead. The picker only offers
    // their allowed list, but a hand-typed `?user=X` could otherwise pull
    // up an engineer's or PM's queue. Snap any disallowed id back to the
    // lead's own queue.
    if ($isFreelancerLeadOnly && ! $showAll && $selectedUserId
        && ! $assignees->pluck('id')->contains($selectedUserId)) {
        $selectedUserId = (int) $me?->id;
    }

    $heading    = $isAdmin ? 'Team queue' : 'My Queue';
    $subheading = $showAll
        ? 'All employees · ' . now()->format('D, d M Y')
        : ('Spreadsheet-style task queue · ' . now()->format('D, d M Y'));

    // Pre-render hero copy here so the component attributes stay simple —
    // raw-HTML expressions inside `<x-…>` attributes confuse Blade's parser.
    $heroEyebrow  = $isAdmin ? 'Team view' : 'Your queue';
    $heroTitle    = $showAll
        ? 'Every task across <span class="text-gradient">everyone</span>.'
        : 'Every task you own, <span class="text-gradient">in order</span>.';
    $heroSubtitle = $showAll
        ? 'Read-only roll-up — sorted by assigned date, grouped by assignee.'
        : 'Yellow cells are editable inputs (J · K · R). The rest — P · Q · S — recompute live as you save.';

    // For freelancer_lead, "all" means "all assignees they're allowed to
    // see" (freelancers + self) — not literally every employee. The
    // assignee list was already scoped above; reuse those ids here so the
    // showAll query mirrors what the picker offers.
    $allowedAssigneeIds = $isFreelancerLeadOnly
        ? $assignees->pluck('id')->all()
        : null;

    $mainRows = WorkflowTask::withCount('subtasks')
        ->with(['workflow.project.client', 'tsr', 'assignee', 'caseRequests', 'reworkedFrom.tsr'])
        ->when(! $showAll && $selectedUserId, fn($q) => $q->where('assigned_to', $selectedUserId))
        ->when($showAll && $allowedAssigneeIds !== null, fn($q) => $q->whereIn('assigned_to', $allowedAssigneeIds))
        ->when($showAll && $allowedAssigneeIds === null, fn($q) => $q->whereNotNull('assigned_to'))
        ->orderByRaw('COALESCE(queue_order, ?) ASC', [PHP_INT_MAX])
        ->orderBy('assigned_date')
        ->orderBy('id')
        ->get()
        ->map(function (WorkflowTask $t) use ($scheduler, $factor) {
            $pending = $t->caseRequests->firstWhere('status', 'pending');
            // Each row may belong to a different project, so LOD × area is a
            // per-row constant — JS will multiply K and the employee factor
            // against it locally after every save.
            $lodAreaFactor = $factor->complexityMultiplier($t);
            return [
                'id'                     => $t->id,
                'row_key'                => 't' . $t->id,
                'is_subtask'             => false,
                'has_subtasks'           => ($t->subtasks_count ?? 0) > 0,
                'parent_id'              => null,
                'parent_name'            => null,
                'reworked_from_name'     => $t->reworkedFrom?->tsr?->name ?? $t->reworkedFrom?->name,
                'status'                 => $t->status,
                'employee_status'        => $t->employee_status,
                'client'                 => $t->workflow?->project?->client?->name,
                'condition'              => $t->workflow?->project?->priority,
                'task'                   => $t->tsr?->name ?? $t->name,
                'method'                 => $t->tsr?->method,
                'lod'                    => $t->workflow?->project?->lod,
                'area'                   => $t->workflow?->project?->area,
                'case'                   => $t->case,
                'pending_to_case'        => $pending?->to_case,
                'pending_reason'         => $pending?->reason,
                'assigned_date'          => optional($t->assigned_date)?->format('Y-m-d'),
                'queue_order'            => $t->queue_order,
                'expected_hours'         => $t->expected_hours,
                'employee_hours_factor'  => (float) ($t->employee_hours_factor ?? 1),
                'lod_area_factor'        => round($lodAreaFactor, 4),
                // Actual h base: the TSR's real-effort hours (null = fall back
                // to Client h K). client_factor = case × priority, applied on
                // top of the real-effort base. See FactorCalculator::actualHours.
                'actual_base'            => $factor->actualBaseHours($t),
                'client_factor'          => round($factor->clientFactor($t), 4),
                // case alone — the Actual h fallback re-applies it on top of K.
                'case_factor'            => round($factor->caseFactor($t->case ?? 'Normal'), 4),
                'client_expected_finish' => optional($t->client_expected_finish)?->format('Y-m-d H:i'),
                'actual_expected_finish' => optional($t->actual_expected_finish)?->format('Y-m-d H:i'),
                'manual_override_finish' => optional($t->manual_override_finish)?->format('Y-m-d H:i'),
                'delay_working_days'     => $t->delay_working_days,
                'delay_to_task_ratio'    => $scheduler->delayToTaskRatio($t),
                'assignee_id'            => $t->assigned_to,
                'assignee'               => $t->assignee?->name,
                'assignee_role'          => $t->assignee?->role,
                // Column O (KPI Point) and L (Expected Time) per the master-sheet
                // formula. Server-side because the inputs (TSR baseline, project
                // area, case factors) all live in PHP config.
                'kpi_point'              => $factor->kpiPoint($t),
                'expected_time_kpi'      => $factor->expectedTimeFromKpi($t),
            ];
        });

    // Subtasks are the actual unit of work for any phase that has them. An
    // engineer can be assigned a subtask without owning the parent main task
    // (e.g., the PM owns the phase, the engineer owns one of its deliverables)
    // — those rows would never surface without this second query. LOD/area
    // come from the parent project; case/method come from the parent task.
    $subRows = Subtask::with(['parent.workflow.project.client', 'parent.tsr', 'tsr', 'assignee', 'caseRequests', 'reworkedFrom:id,name'])
        ->when(! $showAll && $selectedUserId, fn($q) => $q->where('assigned_to', $selectedUserId))
        ->when($showAll && $allowedAssigneeIds !== null, fn($q) => $q->whereIn('assigned_to', $allowedAssigneeIds))
        ->when($showAll && $allowedAssigneeIds === null, fn($q) => $q->whereNotNull('assigned_to'))
        ->orderBy('assigned_date')
        ->orderBy('id')
        ->get()
        ->map(function (Subtask $s) use ($factor) {
            $parent     = $s->parent;
            $subPending = $s->caseRequests->firstWhere('status', 'pending');
            $project = $parent?->workflow?->project;
            $lodAreaFactor = $parent ? $factor->complexityMultiplier($parent) : 1.0;
            // Subtask's slice of the parent's real-effort base, in the same
            // proportion its K slice bears to the parent's K (= 1/count). Null
            // when the parent TSR has no actual override → JS falls back to K.
            $parentActualBase = $parent ? $factor->actualBaseHours($parent) : null;
            $subActualBase = ($parentActualBase !== null && (float) $parent->expected_hours > 0)
                ? round($parentActualBase * ((float) $s->expected_hours / (float) $parent->expected_hours), 4)
                : null;
            return [
                'id'                     => $s->id,
                'row_key'                => 's' . $s->id,
                'is_subtask'             => true,
                'parent_id'              => $parent?->id,
                'parent_name'            => $parent?->tsr?->name ?? $parent?->name,
                'reworked_from_name'     => $s->reworkedFrom?->name,
                'reworked_from_id'       => $s->reworked_from_id,
                'status'                 => $s->status,
                'employee_status'        => $s->employee_status,
                'client'                 => $project?->client?->name,
                'condition'              => $project?->priority,
                'task'                   => $s->tsr?->name ?? $s->name,
                'method'                 => $s->tsr?->method ?? $parent?->tsr?->method,
                'lod'                    => $project?->lod,
                'area'                   => $project?->area,
                'case'                   => $s->case ?? 'Normal',
                'pending_to_case'        => $subPending?->to_case,
                'pending_reason'         => $subPending?->reason,
                'assigned_date'          => optional($s->assigned_date)?->format('Y-m-d'),
                'queue_order'            => null,
                'expected_hours'         => $s->expected_hours,
                // Inherit the parent task's engineer factor so the subtask's
                // Actual h reflects the assignee's speed (hardcoding 1.0 dropped it).
                'employee_hours_factor'  => (float) ($parent->employee_hours_factor ?? 1),
                'lod_area_factor'        => round($lodAreaFactor, 4),
                'actual_base'            => $subActualBase,
                // Use the SUBTASK's own case (a rework subtask carries edit/
                // redesign) for its Actual h — client_factor = case × priority,
                // case_factor = case alone for the K fallback.
                'client_factor'          => round($factor->caseFactor($s->case ?? 'Normal') * $factor->priorityFactor($project?->priority ?? 'standard'), 4),
                'case_factor'            => round($factor->caseFactor($s->case ?? 'Normal'), 4),
                // Subtasks share their parent's P/Q/S/T chain — they don't
                // own those values themselves.
                'client_expected_finish' => null,
                'actual_expected_finish' => null,
                'manual_override_finish' => null,
                'delay_working_days'     => null,
                'delay_to_task_ratio'    => null,
                'assignee_id'            => $s->assigned_to,
                'assignee'               => $s->assignee?->name,
                'assignee_role'          => $s->assignee?->role,
                // KPI Point lives on the parent main task; show it on the
                // subtask row for context but flag it as inherited.
                'kpi_point'              => $parent ? $factor->kpiPoint($parent) : null,
                'expected_time_kpi'      => $parent ? $factor->expectedTimeFromKpi($parent) : null,
            ];
        });

    // Ad-hoc tasks live outside the project/workflow/TSR pipeline (see
    // AdHocTask migration). They don't carry P/Q/S because they don't
    // chain — but they still belong on the engineer's queue so /sheet
    // shows everything the assignee is on the hook for. Status column is
    // their own (open/in_progress/done/cancelled), KPI is the raw value
    // from ad_hoc_tasks.kpi_point (no FactorCalculator math).
    $extrasRows = AdHocTask::with('assignee:id,name,role')
        ->when(! $showAll && $selectedUserId, fn ($q) => $q->where('assigned_to', $selectedUserId))
        ->when($showAll && $allowedAssigneeIds !== null, fn ($q) => $q->whereIn('assigned_to', $allowedAssigneeIds))
        ->when($showAll && $allowedAssigneeIds === null, fn ($q) => $q->whereNotNull('assigned_to'))
        ->orderBy('assigned_date')
        ->orderBy('id')
        ->get()
        ->map(fn (AdHocTask $t) => [
            'id'                     => $t->id,
            'row_key'                => 'e' . $t->id,
            'is_subtask'             => false,
            'is_extra'               => true,
            'parent_id'              => null,
            'parent_name'            => null,
            'reworked_from_name'     => null,
            'status'                 => $t->status,
            'employee_status'        => $t->employee_status,
            'client'                 => null,
            'condition'              => null,
            'task'                   => $t->name,
            'method'                 => 'extra',
            'lod'                    => null,
            'area'                   => null,
            'case'                   => null,
            'pending_to_case'        => null,
            'pending_reason'         => null,
            'assigned_date'          => optional($t->assigned_date)?->format('Y-m-d'),
            'queue_order'            => null,
            'expected_hours'         => $t->hours,
            'employee_hours_factor'  => 1.0,
            'lod_area_factor'        => 1.0,
            'client_expected_finish' => null,
            'actual_expected_finish' => null,
            // Ad-hoc has no scheduler / no R override field, but the
            // model auto-stamps `completed_at` when the assignee flips
            // employee_status to done — surface that timestamp in the
            // R column so the sheet reads consistently.
            'manual_override_finish' => optional($t->completed_at)?->format('Y-m-d H:i'),
            'delay_working_days'     => null,
            'delay_to_task_ratio'    => null,
            'assignee_id'            => $t->assigned_to,
            'assignee'               => $t->assignee?->name,
            'assignee_role'          => $t->assignee?->role,
            // KPI / Expected h come from the row itself, not FactorCalculator.
            'kpi_point'              => $t->kpi_point !== null ? (float) $t->kpi_point : null,
            'expected_time_kpi'      => (float) $t->hours,
        ]);

    // Merge then sort to match the existing main-task ordering: queue_order
    // (admin drag-and-drop) wins, then assigned_date, then id. Subtasks +
    // extras have no queue_order so they fall in with the unordered tail.
    $rows = $mainRows->concat($subRows)->concat($extrasRows)
        ->sortBy([
            fn ($a, $b) => ($a['queue_order'] ?? PHP_INT_MAX) <=> ($b['queue_order'] ?? PHP_INT_MAX),
            fn ($a, $b) => strcmp((string) ($a['assigned_date'] ?? '9999-12-31'), (string) ($b['assigned_date'] ?? '9999-12-31')),
            fn ($a, $b) => ($a['is_subtask'] ? 1 : 0) <=> ($b['is_subtask'] ? 1 : 0),
            fn ($a, $b) => $a['id'] <=> $b['id'],
        ])
        ->values();
@endphp

<x-layout heading="{{ $heading }}" subheading="{{ $subheading }}">

    <x-page-hero
        :eyebrow="$heroEyebrow"
        :title="$heroTitle"
        :subtitle="$heroSubtitle"
        tone="amber">
        @if($canPickEmployee)
            <select onchange="window.location.search='user='+this.value"
                    class="text-sm bg-white/10 border-0 text-white rounded-xl px-3 py-2 focus:bg-white/20 focus:ring-2 focus:ring-white/40 transition">
                <option value="all" @selected($showAll) class="text-slate-900">★ All employees</option>
                @foreach($assignees as $u)
                    <option value="{{ $u->id }}" @selected(! $showAll && $u->id === $selectedUserId) class="text-slate-900">{{ $u->name }} · {{ $u->role }}</option>
                @endforeach
            </select>
        @else
            <div class="inline-flex items-center gap-2 text-sm text-slate-200 bg-white/10 rounded-xl px-3 py-2">
                <div class="h-6 w-6 rounded-full bg-linear-to-br from-sky-400 to-indigo-500 flex items-center justify-center text-xs font-semibold">{{ strtoupper(substr($me?->name ?? '?', 0, 1)) }}</div>
                {{ $me?->name }}
            </div>
        @endif
    </x-page-hero>

    <div class="mt-5 mb-3 flex items-center justify-between gap-3 text-xs">
        <div class="flex items-center gap-3 text-slate-500">
            <span class="inline-flex items-center gap-1.5">
                <span class="h-2 w-2 rounded-full bg-amber-300"></span>
                Yellow cells are editable
            </span>
            <span class="hidden sm:inline-flex items-center gap-1.5">
                <span class="h-2 w-2 rounded-full bg-indigo-300"></span>
                Indented rows are subtasks
            </span>
        </div>
        <div class="text-slate-400">
            Inline edits autosave on <kbd class="ml-1 px-1.5 py-0.5 bg-slate-100 rounded text-slate-600">change</kbd>
        </div>
    </div>

    <div x-data="queueGrid({{ Js::from($rows) }}, { canReorder: {{ $canReorder ? 'true' : 'false' }} })">

    {{-- Request modal --}}
    <div x-show="reqOpen" x-cloak x-transition.opacity
         class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4">
        <div @click.outside="closeRequest()"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="opacity-0 scale-95"
             x-transition:enter-end="opacity-100 scale-100"
             class="bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                <div>
                    <h3 class="text-base font-semibold">Request scope change</h3>
                    <p class="text-xs text-slate-500" x-text="reqTask?.task"></p>
                </div>
                <button @click="closeRequest()" class="text-slate-400 hover:text-slate-700 p-1">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="p-5 space-y-4">
                <div>
                    <label class="block text-xs font-medium text-slate-600 mb-1.5">Requested case <span class="text-rose-500">*</span></label>
                    <div class="grid grid-cols-2 gap-2">
                        <button @click.prevent="reqDraft.to_case = 'edit'"
                                type="button"
                                class="p-3 rounded-xl border-2 text-left transition"
                                :class="reqDraft.to_case === 'edit' ? 'border-amber-400 bg-amber-50' : 'border-slate-200 hover:border-slate-300'">
                            <div class="font-medium text-sm">edit</div>
                            <div class="text-[10px] text-slate-500 mt-0.5">Minor edits · ~27% of base hours</div>
                        </button>
                        <button @click.prevent="reqDraft.to_case = 'redesign'"
                                type="button"
                                class="p-3 rounded-xl border-2 text-left transition"
                                :class="reqDraft.to_case === 'redesign' ? 'border-rose-400 bg-rose-50' : 'border-slate-200 hover:border-slate-300'">
                            <div class="font-medium text-sm">redesign</div>
                            <div class="text-[10px] text-slate-500 mt-0.5">Significant rework · ~79% of base hours</div>
                        </button>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-600 mb-1.5">Reason <span class="text-rose-500">*</span></label>
                    <textarea x-model="reqDraft.reason" rows="4" required minlength="5"
                              placeholder="Explain why this task's scope changed (visible to admin/PM)…"
                              class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition"></textarea>
                </div>
                <div x-show="reqError" x-text="reqError" class="text-xs text-rose-600 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2"></div>
            </div>
            <div class="px-5 py-4 border-t border-slate-100 bg-slate-50/50 flex justify-end gap-2">
                <button @click="closeRequest()" class="text-sm text-slate-600 hover:text-slate-900 px-4 py-2">Cancel</button>
                <button @click="submitRequest()" :disabled="!reqDraft.to_case || !reqDraft.reason || reqDraft.reason.length < 5 || reqBusy"
                        class="text-sm font-semibold text-white bg-linear-to-r from-indigo-500 via-violet-500 to-fuchsia-500 disabled:opacity-50 hover:scale-[1.02] disabled:hover:scale-100 rounded-xl px-4 py-2 shadow-md transition">
                    <span x-show="!reqBusy">Send request</span>
                    <span x-show="reqBusy" x-cloak>Sending…</span>
                </button>
            </div>
        </div>
    </div>

    {{-- Empty state when the user has no work at all. Keep it inside the
         x-data scope so it can hide the moment a row is added without a reload. --}}
    <div x-show="rows.length === 0"
         x-cloak
         class="bg-white rounded-3xl border border-dashed border-slate-300 px-6 py-14 text-center shadow-sm">
        <div class="mx-auto h-12 w-12 rounded-2xl bg-linear-to-br from-sky-100 to-indigo-100 text-indigo-500 flex items-center justify-center mb-3">
            <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-6a2 2 0 012-2h2a2 2 0 012 2v6m-9 4h14a2 2 0 002-2V7a2 2 0 00-2-2h-5l-2-2H5a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
        </div>
        <div class="text-sm font-semibold text-slate-700">Nothing in your queue yet</div>
        <div class="text-xs text-slate-500 mt-1">When admin/PM assigns you work, it'll appear here.</div>
    </div>

    {{-- When showing every employee, render a separate card+table per
         assignee so admins can read each queue in isolation. The single-user
         view collapses to one untitled group. --}}
    <template x-for="group in groupedRows()" :key="group.key">
    <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden lift-in lift-in-2 mb-5">

        @if($showAll)
            <div class="px-4 py-3 bg-linear-to-r from-indigo-50 via-sky-50 to-white border-b border-slate-200 flex items-center gap-3">
                <div class="h-9 w-9 rounded-full bg-linear-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center text-sm font-semibold shadow-sm ring-2 ring-white"
                     x-text="(group.name ?? '?')[0]?.toUpperCase()"></div>
                <div class="leading-tight">
                    <div class="font-semibold text-sm text-slate-800" x-text="group.name ?? '— Unassigned —'"></div>
                    <div class="text-[10px] uppercase tracking-widest text-slate-400" x-text="group.role ?? ''"></div>
                </div>
                <span class="ml-auto inline-flex items-center gap-1 text-[11px] text-slate-600 bg-white/70 ring-1 ring-slate-200 rounded-full px-2.5 py-1">
                    <span class="font-semibold tabular-nums" x-text="group.rows.length"></span>
                    <span class="text-slate-400">items</span>
                </span>
            </div>
        @endif

        <div class="overflow-x-auto">
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-600 sticky top-0 z-10">
                    <tr class="border-b border-slate-200">
                        @if($canReorder)
                            <th class="px-1 py-2 text-center font-medium w-6" title="Drag to reorder this employee's queue"></th>
                        @endif
                        <th class="px-2 py-2 text-left font-medium w-10">#</th>
                        <th class="px-2 py-2 text-left font-medium" title="Workflow status — admin/PM only">Workflow</th>
                        <th class="px-2 py-2 text-left font-medium bg-amber-50" title="Your personal progress on this task">My status</th>
                        <th class="px-2 py-2 text-left font-medium">Client</th>
                        <th class="px-2 py-2 text-left font-medium">Cond.</th>
                        <th class="px-2 py-2 text-left font-medium">Task</th>
                        <th class="px-2 py-2 text-left font-medium">LOD</th>
                        <th class="px-2 py-2 text-left font-medium">Method</th>
                        <th class="px-2 py-2 text-right font-medium">Area</th>
                        <th class="px-2 py-2 text-left font-medium">Case</th>
                        <th class="px-2 py-2 text-left font-medium bg-amber-50">J · Assigned</th>
                        <th class="px-2 py-2 text-right font-medium bg-amber-50" title="Client-promised hours: TSR base × case × priority. LOD and area do NOT affect this — they only stretch the actual Q chain.">K · Client h</th>
                        <th class="px-2 py-2 text-right font-medium" title="Actual hours = K × LOD × area × employee factor. Read-only.">Actual h</th>
                        <th class="px-2 py-2 text-right font-medium bg-violet-50" title="KPI Point: Baseline × 4 × [1 + (Area − 400)/800] × TSR.factor × case (Normal 1.00 · Edit 0.27 · Redesign 0.79). Subtasks inherit the parent task's KPI.">O · KPI</th>
                        <th class="px-2 py-2 text-right font-medium bg-violet-50" title="Expected Time = KPI ÷ 4 (8h fallback when KPI is empty/leave).">L · Expected h</th>
                        <th class="px-2 py-2 text-left font-medium" title="Client-promised finish = assigned date + K. Fixed against LOD/area; only priority moves it.">P · Client expec.</th>
                        <th class="px-2 py-2 text-left font-medium" title="Actual employee finish = chain start + K × LOD × area × employee factor.">Q · Expected</th>
                        <th class="px-2 py-2 text-left font-medium bg-amber-50">R · Override</th>
                        <th class="px-2 py-2 text-right font-medium" title="Delay to client: working days between P and (R || Q), shown as percentage where 1 working day = 100%.">S · Delay (client)</th>
                        <th class="px-2 py-2 text-right font-medium" title="Delay to task: (R − Q) calendar days × workday hours ÷ K. Skipped for Client Meetings or undelivered tasks.">T · Delay (task)</th>
                    </tr>
                </thead>
                <tbody x-init="initSortable($el, group)">
                    <template x-for="(row, idx) in group.rows" :key="row.row_key">
                        {{-- Only main workflow-task rows carry queue_order. Subtask rows
                             share their parent's chain, and ad-hoc (extra) rows live in
                             a different table entirely — both must be excluded from drag
                             so /tasks/reorder isn't fed ids that don't exist in
                             workflow_tasks. --}}
                        <tr class="border-b border-slate-100 transition-colors"
                            :data-task-id="(row.is_subtask || row.is_extra) ? '' : row.id"
                            :data-subtask="row.is_subtask ? 'true' : 'false'"
                            :draggable="(canReorder && !row.is_subtask && !row.is_extra) ? 'true' : 'false'"
                            :class="[
                                row._saving && 'opacity-60',
                                row.is_subtask
                                    ? 'bg-indigo-50/25 hover:bg-indigo-50/50 border-l-2 border-l-indigo-300'
                                    : (row.is_extra
                                        ? 'bg-rose-50/25 hover:bg-rose-50/50 border-l-2 border-l-rose-300'
                                        : (idx % 2 === 1 ? 'bg-slate-50/40 hover:bg-slate-100/60' : 'hover:bg-slate-50/60')),
                            ]">
                            @if($canReorder)
                                <td class="px-1 py-1.5 text-center select-none"
                                    :class="(row.is_subtask || row.is_extra)
                                        ? 'text-slate-200'
                                        : 'cursor-grab active:cursor-grabbing text-slate-300 hover:text-slate-600 drag-handle'"
                                    :title="(row.is_subtask || row.is_extra) ? '' : 'Drag to reorder'">
                                    <svg x-show="!row.is_subtask && !row.is_extra" class="h-3.5 w-3.5 inline-block" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                                </td>
                            @endif
                            <td class="px-2 py-1.5 text-slate-400 tabular-nums" x-text="idx + 1"></td>

                            <td class="px-2 py-1.5">
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide"
                                      :class="statusTone(row.status)">
                                    <span class="h-1.5 w-1.5 rounded-full" :class="statusDot(row.status)"></span>
                                    <span x-text="row.status"></span>
                                </span>
                            </td>

                            {{-- My status: editable by the assignee. Once "done", the engineer is
                                 locked out — only an approved case-change reopens the row. The
                                 dropdown is also hidden when the task row is `locked` (workflow
                                 hasn't opened it yet) — admin/PM can still edit via the project
                                 detail page.
                                 x-show (CSS toggle) instead of x-if (DOM teardown) so the @change
                                 handler is guaranteed to fire when the user picks Done — x-if's
                                 DOM removal can race the change-event listener. --}}
                            <td class="px-2 py-1.5 bg-amber-50/30">
                                @php $managerSheet = $canEditCaseDirectly ? 'true' : 'false'; @endphp
                                <select x-show="row.employee_status !== 'done' && (row.status !== 'locked' || {{ $managerSheet }})"
                                        x-model="row.employee_status" @change="save(row, 'employee_status')"
                                        x-init="$nextTick(() => { $el.value = row.employee_status })"
                                        :class="{
                                            'bg-slate-100 text-slate-700 ring-slate-200': row.employee_status === 'to_do',
                                            'bg-amber-100 text-amber-700 ring-amber-200': row.employee_status === 'in_progress',
                                        }"
                                        class="appearance-none cursor-pointer text-[11px] font-medium pl-2.5 pr-6 py-0.5 rounded-full ring-1 hover:brightness-95 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition">
                                    <option value="to_do">To do</option>
                                    <option value="in_progress">In progress</option>
                                    <option value="done">Done</option>
                                </select>
                                <span x-show="row.status === 'locked' && !{{ $managerSheet }}"
                                      class="inline-flex items-center gap-1 text-[11px] font-medium px-2 py-0.5 rounded-full bg-slate-100 text-slate-500 ring-1 ring-slate-200"
                                      title="Prerequisites must finish before you can start this task.">
                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 11V7a5 5 0 0110 0v4M5 11h14v10H5V11z"/></svg>
                                    Locked
                                </span>
                                <span x-show="row.employee_status === 'done' && row.status !== 'locked'"
                                      class="inline-flex items-center gap-1 text-[11px] font-medium px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 ring-1 ring-emerald-200"
                                      title="You marked this done. Request an edit/redesign to reopen.">
                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                    Done · locked
                                </span>
                            </td>

                            <td class="px-2 py-1.5 text-slate-700 font-medium" x-text="row.client ?? '—'"></td>
                            <td class="px-2 py-1.5">
                                <template x-if="row.condition">
                                    <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-full text-[10px] uppercase tracking-wide ring-1"
                                          :class="{
                                              'bg-slate-50 text-slate-600 ring-slate-200':   row.condition === 'standard',
                                              'bg-amber-50 text-amber-700 ring-amber-200':   row.condition === 'priority',
                                              'bg-rose-50  text-rose-700  ring-rose-200':    row.condition === 'critical',
                                          }">
                                        <span class="h-1.5 w-1.5 rounded-full"
                                              :class="{
                                                  'bg-slate-400': row.condition === 'standard',
                                                  'bg-amber-500': row.condition === 'priority',
                                                  'bg-rose-500':  row.condition === 'critical',
                                              }"></span>
                                        <span x-text="row.condition"></span>
                                    </span>
                                </template>
                                <span x-show="!row.condition" class="text-slate-400 text-xs">—</span>
                            </td>
                            <td class="px-2 py-1.5">
                                <div class="flex flex-col leading-tight">
                                    <template x-if="row.is_subtask">
                                        <span class="text-[9px] uppercase tracking-widest text-indigo-500"
                                              :title="`Subtask of: ${row.parent_name ?? ''}`">
                                            ↳ subtask · <span x-text="row.parent_name ?? '—'"></span>
                                        </span>
                                    </template>
                                    {{-- Rework spawned by an approved edit/redesign case request. --}}
                                    <template x-if="row.reworked_from_name">
                                        <span class="text-[9px] uppercase tracking-widest text-violet-600"
                                              :title="`Rework (${row.case}) of: ${row.reworked_from_name}`">
                                            ↻ rework of <span x-text="row.reworked_from_name"></span>
                                        </span>
                                    </template>
                                    <span class="font-medium" x-text="row.task ?? '—'"></span>
                                </div>
                            </td>
                            <td class="px-2 py-1.5 text-slate-500" x-text="row.lod ?? '—'"></td>
                            <td class="px-2 py-1.5 text-slate-500" x-text="row.method ?? '—'"></td>
                            <td class="px-2 py-1.5 text-right tabular-nums text-slate-500" x-text="row.area === -1 ? '—' : (row.area ?? '—')"></td>

                            {{-- Case: editable for admin/PM, request-only for engineers.
                                 Subtasks inherit case from their parent main task — show as
                                 read-only text (the request flow lives on the parent row). --}}
                            <td class="px-2 py-1.5">
                                <template x-if="row.is_subtask">
                                    <div class="flex items-center gap-1.5">
                                        <span class="text-xs text-slate-500" x-text="row.case ?? '—'"></span>
                                        <template x-if="row.pending_to_case">
                                            <a href="{{ route('approvals.page') }}"
                                               :title="`Requested ${row.pending_to_case} — reason: ${row.pending_reason || '(none)'}`"
                                               class="text-[9px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 hover:bg-amber-200 transition">
                                                pending: <span x-text="row.pending_to_case"></span>
                                            </a>
                                        </template>
                                        {{-- The assignee requests edit/redesign on just this subtask.
                                             Hidden for rework subtasks and locked rows. --}}
                                        <template x-if="!row.pending_to_case && !row.reworked_from_id && row.status !== 'locked' && String(row.assignee_id) === String({{ (int) $me?->id }})">
                                            <button @click="openRequest(row, true)" class="text-[10px] text-indigo-600 hover:underline">request</button>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="!row.is_subtask">
                                @if($canEditCaseDirectly)
                                    <div class="flex items-center gap-1.5">
                                        <div class="relative inline-block">
                                            <select x-model="row.case" @change="save(row, 'case')"
                                                    x-init="$nextTick(() => { $el.value = row.case })"
                                                    :class="{
                                                        'bg-slate-100 text-slate-700 ring-slate-200': row.case === 'Normal',
                                                        'bg-amber-100 text-amber-700 ring-amber-200': row.case === 'edit',
                                                        'bg-rose-100  text-rose-700  ring-rose-200':  row.case === 'redesign',
                                                    }"
                                                    class="appearance-none cursor-pointer text-[11px] font-medium pl-2.5 pr-6 py-0.5 rounded-full ring-1 hover:brightness-95 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition">
                                                <option>Normal</option>
                                                <option>edit</option>
                                                <option>redesign</option>
                                            </select>
                                            <svg class="absolute right-1.5 top-1/2 -translate-y-1/2 h-3 w-3 pointer-events-none"
                                                 :class="{
                                                     'text-slate-500': row.case === 'Normal',
                                                     'text-amber-600': row.case === 'edit',
                                                     'text-rose-600':  row.case === 'redesign',
                                                 }"
                                                 fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
                                            </svg>
                                        </div>
                                        <template x-if="row.pending_to_case">
                                            <a href="{{ route('approvals.page') }}"
                                               :title="`Requested ${row.pending_to_case} — reason: ${row.pending_reason || '(none)'}`"
                                               class="text-[9px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 hover:bg-amber-200 transition">
                                                pending: <span x-text="row.pending_to_case"></span>
                                            </a>
                                        </template>
                                    </div>
                                @else
                                    <div class="flex items-center gap-1.5">
                                        <span class="text-xs text-slate-700" x-text="row.case"></span>
                                        <template x-if="row.pending_to_case">
                                            <span class="text-[9px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700"
                                                  :title="`Pending: requested ${row.pending_to_case}`">
                                                pending: <span x-text="row.pending_to_case"></span>
                                            </span>
                                        </template>
                                        {{-- Request on the phase only when it has NO subtasks; with
                                             subtasks, edit/redesign is requested per-subtask row. --}}
                                        <template x-if="!row.pending_to_case && !row.has_subtasks">
                                            <button @click="openRequest(row)"
                                                    class="text-[10px] text-indigo-600 hover:underline">
                                                request
                                            </button>
                                        </template>
                                        <template x-if="!row.pending_to_case && row.has_subtasks">
                                            <span class="text-[10px] text-slate-400" title="This phase has subtasks — request an edit/redesign on a specific subtask row.">per subtask</span>
                                        </template>
                                    </div>
                                @endif
                                </template>
                            </td>

                            {{-- J: Assigned date. Only admin/PM edit it; everyone else sees it
                                 read-only (the backend rejects non-manager edits anyway).
                                 Subtask date is set via project-detail, read-only here too. --}}
                            <td class="px-2 py-1.5 bg-amber-50/30">
                                @if($canEditCaseDirectly)
                                    <template x-if="!row.is_subtask">
                                        <input type="date" class="bg-transparent text-xs border-0 px-1 py-0.5 -mx-1 rounded hover:bg-white focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none w-32"
                                               x-model="row.assigned_date"
                                               @change="save(row, 'assigned_date')">
                                    </template>
                                    <template x-if="row.is_subtask">
                                        <span class="text-xs text-slate-500 tabular-nums" x-text="row.assigned_date ?? '—'"></span>
                                    </template>
                                @else
                                    <span class="text-xs text-slate-500 tabular-nums" x-text="row.assigned_date ?? '—'"></span>
                                @endif
                            </td>

                            {{-- K: Expected hours. Only admin/PM edit it; everyone else sees it
                                 read-only. Subtasks own a slice of the parent's K (re-derived on
                                 every save), so they're read-only regardless. --}}
                            <td class="px-2 py-1.5 bg-amber-50/30 text-right">
                                @if($canEditCaseDirectly)
                                    <template x-if="!row.is_subtask">
                                        <input type="number" step="0.25" min="0"
                                               class="bg-transparent text-xs border-0 px-1 py-0.5 -mx-1 rounded text-right tabular-nums w-20 hover:bg-white focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                               x-model="row.expected_hours"
                                               @change="save(row, 'expected_hours')">
                                    </template>
                                    <template x-if="row.is_subtask">
                                        <span class="text-xs text-slate-500 tabular-nums" x-text="row.expected_hours ?? '—'"></span>
                                    </template>
                                @else
                                    <span class="text-xs text-slate-500 tabular-nums" x-text="row.expected_hours ?? '—'"></span>
                                @endif
                            </td>

                            {{-- Actual h: derived (K × LOD × area × employee factor). Read-only. --}}
                            <td class="px-2 py-1.5 text-right tabular-nums text-slate-500"
                                :title="row.actual_base != null
                                    ? `Actual base ${row.actual_base}h × case·priority (${(row.client_factor ?? 1).toFixed(2)}) × LOD·area (${(row.lod_area_factor ?? 1).toFixed(2)}) × employee (${(row.employee_hours_factor ?? 1).toFixed(2)})`
                                    : `K (${row.expected_hours ?? '—'}h) × LOD·area (${(row.lod_area_factor ?? 1).toFixed(2)}) × employee (${(row.employee_hours_factor ?? 1).toFixed(2)})`">
                                <template x-if="actualHours(row) !== null">
                                    <span><span x-text="actualHours(row)"></span>h</span>
                                </template>
                                <span x-show="actualHours(row) === null" class="text-slate-400">—</span>
                            </td>

                            {{-- O · KPI Point — derived server-side from the master-sheet
                                 formula. Subtasks inherit the parent's KPI (and indicate it). --}}
                            <td class="px-2 py-1.5 text-right tabular-nums bg-violet-50/30">
                                <template x-if="row.kpi_point !== null && row.kpi_point !== undefined">
                                    <span class="inline-flex items-center gap-1">
                                        <span class="font-medium text-violet-700" x-text="row.kpi_point"></span>
                                        <span x-show="row.is_subtask" class="text-[9px] uppercase tracking-wide text-violet-400" title="Inherited from parent task">≡</span>
                                    </span>
                                </template>
                                <span x-show="row.kpi_point === null || row.kpi_point === undefined" class="text-slate-400">—</span>
                            </td>

                            {{-- L · Expected h — KPI / 4 (8h fallback when KPI is null). --}}
                            <td class="px-2 py-1.5 text-right tabular-nums bg-violet-50/30 text-slate-600">
                                <template x-if="row.expected_time_kpi !== null && row.expected_time_kpi !== undefined">
                                    <span><span x-text="row.expected_time_kpi"></span>h</span>
                                </template>
                                <span x-show="row.expected_time_kpi === null || row.expected_time_kpi === undefined" class="text-slate-400">—</span>
                            </td>

                            {{-- P: client expected (computed) --}}
                            <td class="px-2 py-1.5 text-slate-500 tabular-nums" x-text="row.client_expected_finish ?? '—'"></td>

                            {{-- Q: actual expected (computed) --}}
                            <td class="px-2 py-1.5 tabular-nums" x-text="row.actual_expected_finish ?? '—'"></td>

                            {{-- R: manual override (actual delivery). Admin/PM only — it also
                                 auto-stamps when they mark the task done. Engineers see it
                                 read-only. Subtasks share the parent chain, so no override. --}}
                            <td class="px-2 py-1.5 bg-amber-50/30">
                                @if($canEditCaseDirectly)
                                    <template x-if="!row.is_subtask">
                                        <input type="datetime-local"
                                               class="bg-transparent text-xs border-0 px-1 py-0.5 -mx-1 rounded w-44 hover:bg-white focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                               :value="row.manual_override_finish ? row.manual_override_finish.replace(' ', 'T') : ''"
                                               @change="row.manual_override_finish = $event.target.value.replace('T',' '); save(row, 'manual_override_finish')">
                                    </template>
                                    <span x-show="row.is_subtask" class="text-xs text-slate-400">—</span>
                                @else
                                    <span class="text-xs text-slate-500 tabular-nums" x-text="row.manual_override_finish ?? '—'"></span>
                                @endif
                            </td>

                            {{-- S: delay to client (computed) — sheet formats this as % where 1 working day = 100%. --}}
                            <td class="px-2 py-1.5 text-right tabular-nums">
                                <template x-if="row.delay_working_days !== null">
                                    <span class="px-2 py-0.5 rounded-full"
                                          :title="(row.delay_working_days > 0 ? '+' : '') + row.delay_working_days + ' working day(s)'"
                                          :class="row.delay_working_days > 0
                                                    ? 'bg-rose-50 text-rose-700'
                                                    : (row.delay_working_days < 0 ? 'bg-sky-50 text-sky-700' : 'bg-emerald-50 text-emerald-700')">
                                        <span x-text="formatDelayDays(row.delay_working_days)"></span>
                                    </span>
                                </template>
                                <span x-show="row.delay_working_days === null" class="text-slate-400">—</span>
                            </td>

                            {{-- T: delay to task (computed live; ratio of (R−Q) workday-hours ÷ K). --}}
                            <td class="px-2 py-1.5 text-right tabular-nums">
                                <template x-if="row.delay_to_task_ratio !== null && row.delay_to_task_ratio !== undefined">
                                    <span class="px-2 py-0.5 rounded-full"
                                          :title="(row.delay_to_task_ratio > 0 ? '+' : '') + (row.delay_to_task_ratio * 100).toFixed(0) + '% of task length'"
                                          :class="row.delay_to_task_ratio > 0
                                                    ? 'bg-rose-50 text-rose-700'
                                                    : (row.delay_to_task_ratio < 0 ? 'bg-sky-50 text-sky-700' : 'bg-emerald-50 text-emerald-700')">
                                        <span x-text="formatPct(row.delay_to_task_ratio)"></span>
                                    </span>
                                </template>
                                <span x-show="row.delay_to_task_ratio === null || row.delay_to_task_ratio === undefined" class="text-slate-400">—</span>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="px-4 py-2.5 bg-slate-50/60 border-t border-slate-200 text-[11px] text-slate-500 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <span class="inline-flex items-center gap-1">
                    <span class="font-semibold tabular-nums text-slate-700" x-text="group.rows.filter(r => !r.is_subtask).length"></span>
                    main
                </span>
                <span class="text-slate-300">·</span>
                <span class="inline-flex items-center gap-1">
                    <span class="font-semibold tabular-nums text-indigo-600" x-text="group.rows.filter(r => r.is_subtask).length"></span>
                    subtasks
                </span>
                <span class="text-slate-300">·</span>
                {{-- Sum KPI only on main rows so subtask inheritance doesn't double-count. --}}
                <span class="inline-flex items-center gap-1">
                    Σ KPI
                    <span class="font-semibold tabular-nums text-violet-700"
                          x-text="group.rows
                              .filter(r => !r.is_subtask && r.kpi_point !== null && r.kpi_point !== undefined)
                              .reduce((s, r) => s + Number(r.kpi_point), 0)
                              .toFixed(2)"></span>
                </span>
            </div>
            <div class="text-slate-400">
                Working hours {{ config('scheduling.workday_start_hour') }}:00–{{ config('scheduling.workday_end_hour') }}:00 · Weekend Fri/Sat
            </div>
        </div>
    </div>
    </template>

    @if($showAll)
        <div class="text-xs text-slate-500 mt-2 flex justify-between">
            {{-- "employees with tasks" makes it clear that the count below
                 matches the rows visible above, NOT the full headcount in
                 the filter dropdown (admins/BizDev with zero tasks won't
                 appear here even though they exist as users). --}}
            <div><span x-text="rows.length"></span> tasks across <span x-text="groupedRows().length"></span> employees with tasks</div>
        </div>
    @endif
    </div>

    <script>
    function queueGrid(initialRows, opts = {}) {
        return {
            rows: initialRows.map(r => ({ ...r, _saving: false })),
            showAll: {{ $showAll ? 'true' : 'false' }},
            canReorder: !!opts.canReorder,

            // Actual h = K × LOD × area × employee_factor. Each row carries
            // its own lod_area_factor because rows can span multiple projects.
            // Resp-method tasks consume zero chain time (handled in TaskScheduler).
            actualHours(row) {
                if (row.method === 'Resp') return 0;
                const la = parseFloat(row.lod_area_factor ?? 1) || 1;
                const ef = parseFloat(row.employee_hours_factor ?? 1) || 1;
                let base;
                if (row.actual_base != null) {
                    // Real-effort base from the TSR × case·priority × LOD·area.
                    base = parseFloat(row.actual_base) * (parseFloat(row.client_factor ?? 1) || 1) * la;
                } else {
                    // Fallback: K × case × LOD·area. K carries priority but not
                    // case, so re-apply case here (matches FactorCalculator).
                    const k = parseFloat(row.expected_hours ?? 0);
                    if (!(k > 0)) return null;
                    base = k * (parseFloat(row.case_factor ?? 1) || 1) * la;
                }
                if (!(base > 0)) return null;
                return Math.round(base * ef * 100) / 100;
            },

            // T column ratio (delay_to_task_ratio) is a fraction of task length,
            // typically [-1, +2]. 100% = one full task-length late. The %
            // rendering stays useful at that range.
            formatPct(value) {
                if (value === null || value === undefined || isNaN(value)) return '—';
                const sign = value > 0 ? '+' : '';
                return sign + Math.round(value * 100) + '%';
            },

            // S column (delay_working_days) is in *days* with the convention
            // "1 working day = 100%" inherited from the master sheet. Always
            // render as % so the column reads consistently regardless of how
            // large the delay grows — chronic overruns become big numbers
            // (+4500%) on purpose; the cell tooltip still shows the raw day
            // count for context.
            formatDelayDays(value) {
                if (value === null || value === undefined || isNaN(value)) return '—';
                const v    = Number(value);
                const sign = v > 0 ? '+' : '';
                return sign + Math.round(v * 100) + '%';
            },

            // Native HTML5 drag-and-drop, wired through event delegation on the
            // <tbody> so newly-rendered rows (after a reorder) keep working
            // without re-attaching listeners. `draggable="true"` is set
            // declaratively via `:draggable="canReorder ..."` on the <tr> —
            // doing it lazily here misses the first dragstart on each row.
            initSortable(tbody, group) {
                if (!this.canReorder) return;
                if (tbody.__sortableBound) return;
                tbody.__sortableBound = true;

                const clearHints = () => {
                    tbody.querySelectorAll('tr').forEach(r => r.classList.remove('ring-2','ring-indigo-300','ring-inset','opacity-40'));
                };

                tbody.addEventListener('dragstart', (e) => {
                    const tr = e.target.closest('tr');
                    if (!tr || !tbody.contains(tr)) return;
                    tbody.__dragRowId = Number(tr.dataset.taskId);
                    e.dataTransfer.effectAllowed = 'move';
                    // Some browsers need a payload before dragstart will fire.
                    try { e.dataTransfer.setData('text/plain', String(tbody.__dragRowId)); } catch (_) {}
                    tr.classList.add('opacity-40');
                });
                tbody.addEventListener('dragend', () => {
                    clearHints();
                    tbody.__dragRowId = null;
                });
                tbody.addEventListener('dragover', (e) => {
                    if (tbody.__dragRowId == null) return;
                    e.preventDefault();
                    e.dataTransfer.dropEffect = 'move';
                    const tr = e.target.closest('tr');
                    if (!tr || !tbody.contains(tr)) return;
                    tbody.querySelectorAll('tr').forEach(r => r.classList.remove('ring-2','ring-indigo-300','ring-inset'));
                    tr.classList.add('ring-2','ring-indigo-300','ring-inset');
                });
                tbody.addEventListener('drop', (e) => {
                    e.preventDefault();
                    const tr = e.target.closest('tr');
                    clearHints();
                    if (!tr || !tbody.contains(tr)) return;
                    const dropRowId = Number(tr.dataset.taskId);
                    const dragRowId = tbody.__dragRowId;
                    tbody.__dragRowId = null;
                    if (!dragRowId || dragRowId === dropRowId) return;
                    this.handleDrop(group, dragRowId, dropRowId);
                });
            },
            async handleDrop(group, dragId, dropId) {
                // groupedRows() builds a fresh wrapper on every render, so
                // mutating `group.rows` doesn't survive — we have to splice
                // `this.rows` (the master array) directly. Because dragging is
                // confined to one assignee's group, moving within the master
                // array preserves group adjacency.
                const fromGlobal = this.rows.findIndex(r => r.id === dragId);
                const toGlobal   = this.rows.findIndex(r => r.id === dropId);
                if (fromGlobal < 0 || toGlobal < 0) return;

                const [moved] = this.rows.splice(fromGlobal, 1);
                // After splicing-out, the destination index may have shifted by 1.
                const adjusted = fromGlobal < toGlobal ? toGlobal - 1 : toGlobal;
                this.rows.splice(adjusted, 0, moved);

                const assigneeId = moved.assignee_id;
                if (!assigneeId) return;
                // Rebuild the per-assignee task list from the new master order.
                // /tasks/reorder validates ids against the workflow_tasks
                // table, so we must exclude both:
                //   - subtask rows (their ids belong to the subtasks table)
                //   - ad-hoc / extra rows (their ids belong to ad_hoc_tasks)
                // Sending those ids triggered "One or more tasks do not
                // belong to this assignee" because the IDs coincidentally
                // matched workflow_tasks rows owned by someone else (or
                // didn't exist there at all).
                const taskIds = this.rows
                    .filter(r => r.assignee_id === assigneeId && !r.is_subtask && !r.is_extra)
                    .map(r => r.id);

                try {
                    const res = await fetch('/tasks/reorder', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                        },
                        body: JSON.stringify({ assignee_id: assigneeId, task_ids: taskIds }),
                    });
                    if (!res.ok) {
                        // Surface the API's clean `message` (e.g. "Task is marked
                        // done…") instead of dumping the raw exception/HTML body.
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'Request failed'));
                    }
                    // Pick up the recomputed P/Q/S/T for every row in this queue.
                    await this.refreshQueue(taskIds);
                } catch (e) {
                    console.error('Reorder failed', e);
                    toast('Reorder failed: ' + e.message, "error");
                }
            },
            async refreshQueue(taskIds) {
                // After a reorder the entire chain may have new Q/S/T values.
                // Refetch each task and copy the recomputed fields onto the
                // matching row in place.
                const fetches = taskIds.map(id =>
                    fetch(`/tasks/${id}`, { headers: { Accept: 'application/json' } })
                        .then(r => r.ok ? r.json() : null)
                        .catch(() => null)
                );
                const results = await Promise.all(fetches);
                for (const fresh of results) {
                    if (!fresh) continue;
                    // Tasks and subtasks have independent id sequences, so disambiguate.
                    const row = this.rows.find(r => !r.is_subtask && r.id === fresh.id);
                    if (!row) continue;
                    if (fresh.client_expected_finish !== undefined) row.client_expected_finish = fresh.client_expected_finish?.replace('T',' ').slice(0,16) ?? null;
                    if (fresh.actual_expected_finish !== undefined) row.actual_expected_finish = fresh.actual_expected_finish?.replace('T',' ').slice(0,16) ?? null;
                    if (fresh.manual_override_finish !== undefined) row.manual_override_finish = fresh.manual_override_finish?.replace('T',' ').slice(0,16) ?? null;
                    if (fresh.delay_working_days !== undefined) row.delay_working_days = fresh.delay_working_days;
                    if (fresh.queue_order !== undefined) row.queue_order = fresh.queue_order;
                    if (fresh.employee_hours_factor !== undefined) row.employee_hours_factor = Number(fresh.employee_hours_factor) || 1;
                }
                // T isn't persisted, so recompute locally from the refreshed Q + R.
                for (const id of taskIds) {
                    const row = this.rows.find(r => r.id === id);
                    if (row) row.delay_to_task_ratio = this.computeDelayToTask(row);
                }
            },
            computeDelayToTask(row) {
                if (row.method === 'Client Meeting') return null;
                if (!row.manual_override_finish || !row.actual_expected_finish) return null;
                const hours = parseFloat(row.expected_hours ?? 0);
                if (!(hours > 0)) return null;
                const r = new Date(row.manual_override_finish.replace(' ', 'T'));
                const q = new Date(row.actual_expected_finish.replace(' ', 'T'));
                if (isNaN(r) || isNaN(q)) return null;
                const days = (r.getTime() - q.getTime()) / 86400000;
                // hoursPerDay from server config (Blade-injected). Match PHP
                // round() (half away from zero) so the live value equals the
                // server's delayToTaskRatio after a save.
                const ratio = days * {{ (int) config('scheduling.workday_end_hour') - (int) config('scheduling.workday_start_hour') }} / hours;
                return Math.sign(ratio) * Math.round(Math.abs(ratio) * 10000) / 10000;
            },

            // Group rows under their assignee so the admin view can render
            // one table per employee. Single-user view falls back to a
            // single group with no header.
            groupedRows() {
                if (!this.showAll) {
                    return [{ key: '__self__', name: null, role: null, rows: this.rows }];
                }
                const groups = new Map();
                for (const r of this.rows) {
                    const key = r.assignee ?? '__unassigned__';
                    if (!groups.has(key)) {
                        groups.set(key, { key, name: r.assignee ?? null, role: r.assignee_role ?? null, rows: [] });
                    }
                    groups.get(key).rows.push(r);
                }
                return Array.from(groups.values())
                    .sort((a, b) => (a.name ?? '').localeCompare(b.name ?? ''));
            },

            // Case-request modal state. Targets a main task OR a single subtask
            // (a phase with subtasks requests per-subtask).
            reqOpen: false,
            reqTask: null,
            reqIsSubtask: false,
            reqDraft: { to_case: '', reason: '' },
            reqError: '',
            reqBusy: false,

            openRequest(row, isSubtask = false) {
                this.reqTask      = row;
                this.reqIsSubtask = isSubtask;
                this.reqDraft     = { to_case: '', reason: '' };
                this.reqError     = '';
                this.reqOpen      = true;
            },
            closeRequest() {
                this.reqOpen      = false;
                this.reqTask      = null;
                this.reqIsSubtask = false;
                this.reqError     = '';
            },
            async submitRequest() {
                this.reqError = ''; this.reqBusy = true;
                try {
                    const url = this.reqIsSubtask
                        ? `/subtasks/${this.reqTask.id}/case-requests`
                        : `/tasks/${this.reqTask.id}/case-requests`;
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                        body: JSON.stringify(this.reqDraft),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'failed'));
                    }
                    // Show pending chip locally without reload
                    this.reqTask.pending_to_case = this.reqDraft.to_case;
                    this.reqTask.pending_reason  = this.reqDraft.reason;
                    this.closeRequest();
                } catch (e) {
                    this.reqError = e.message;
                } finally {
                    this.reqBusy = false;
                }
            },

            statusTone(s) {
                return {
                    locked:      'bg-slate-100 text-slate-500',
                    open:        'bg-sky-100 text-sky-700',
                    in_progress: 'bg-amber-100 text-amber-700',
                    done:        'bg-emerald-100 text-emerald-700',
                    skipped:     'bg-slate-100 text-slate-400',
                }[s] ?? 'bg-slate-100 text-slate-500';
            },
            statusDot(s) {
                return {
                    locked: 'bg-slate-400', open: 'bg-sky-500',
                    in_progress: 'bg-amber-500', done: 'bg-emerald-500',
                    skipped: 'bg-slate-300',
                }[s] ?? 'bg-slate-400';
            },
            async save(row, field) {
                row._saving = true;
                try {
                    const payload = {};
                    payload[field] = row[field];
                    // Route the PATCH to the table the row actually belongs
                    // to. Without this branch, ad-hoc rows used to PATCH
                    // /tasks/{id}, where the backend then searched
                    // workflow_tasks for that id and either 404'd or
                    // matched a different engineer's task — surfacing as
                    // "Only the assigned engineer can update their task
                    // status" even when the user was the actual assignee
                    // of the ad-hoc row.
                    const url = row.is_subtask ? `/subtasks/${row.id}`
                              : row.is_extra   ? `/ad-hoc-tasks/${row.id}`
                              :                  `/tasks/${row.id}`;
                    const res = await fetch(url, {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                        },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) {
                        // Surface the API's clean `message` (e.g. "Task is marked
                        // done…") instead of dumping the raw exception/HTML body.
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'Request failed'));
                    }
                    // Subtasks share the parent's P/Q/S/T chain — no refetch.
                    if (row.is_subtask) return;
                    // Ad-hoc rows have no scheduler, but the AdHocTask
                    // saving hook auto-stamps completed_at when the
                    // assignee flips employee_status to done (the R-column
                    // equivalent). Pull the fresh row so the R column
                    // reflects that timestamp without a page reload.
                    if (row.is_extra) {
                        const r = await fetch(`/ad-hoc-tasks/${row.id}`, {headers: {'Accept': 'application/json'}});
                        if (r.ok) {
                            const fresh = await r.json();
                            row.manual_override_finish = fresh.completed_at
                                ? String(fresh.completed_at).replace('T',' ').slice(0,16)
                                : null;
                            if (fresh.status !== undefined) row.status = fresh.status;
                        }
                        return;
                    }
                    // After PATCH, refetch the row to pick up recomputed P/Q/S.
                    // If the refetch fails for any reason, the optimistic local
                    // value is authoritative — never blank out fields just
                    // because the GET returned an error JSON.
                    const refetch = await fetch(`/tasks/${row.id}`, {
                        headers: {'Accept': 'application/json'},
                    });
                    if (!refetch.ok) return;
                    const fresh = await refetch.json();
                    const updates = {};
                    const setIfPresent = (key, value) => {
                        if (value !== undefined) updates[key] = value;
                    };
                    setIfPresent('client_expected_finish', fresh.client_expected_finish?.replace('T',' ').slice(0,16) ?? null);
                    setIfPresent('actual_expected_finish', fresh.actual_expected_finish?.replace('T',' ').slice(0,16) ?? null);
                    setIfPresent('manual_override_finish', fresh.manual_override_finish?.replace('T',' ').slice(0,16) ?? null);
                    setIfPresent('delay_working_days', fresh.delay_working_days);
                    setIfPresent('expected_hours', fresh.expected_hours);
                    setIfPresent('employee_hours_factor', fresh.employee_hours_factor !== undefined ? (Number(fresh.employee_hours_factor) || 1) : undefined);
                    setIfPresent('employee_status', fresh.employee_status);
                    Object.assign(row, updates);
                    // Recompute T locally from the refreshed Q/R/K — it's not
                    // stored, so the API never sends it back.
                    row.delay_to_task_ratio = this.computeDelayToTask(row);
                } catch (e) {
                    console.error('Save failed', e);
                    toast('Save failed: ' + e.message, "error");
                } finally {
                    row._saving = false;
                }
            },
        };
    }
    </script>
</x-layout>
