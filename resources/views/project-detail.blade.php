@php
    /** @var \App\Models\Project $project */
    use App\Models\Tsr;
    use App\Models\User;
    use App\Models\WorkflowTemplate;
    use App\Services\FactorCalculator;
    use App\Services\TaskScheduler;

    $me = auth()->user();
    $canEditCaseDirectly = $me?->hasRole('admin', 'pm');
    $canManageWorkflowStatus = $me?->hasRole('admin', 'pm');

    $project->load(
        'client',
        'workflow.tasks.tsr',
        'workflow.tasks.reworkedFrom.tsr',
        'workflow.tasks.assignee',
        'workflow.tasks.caseRequests',
        'workflow.tasks.prerequisites:id,name',
        'workflow.tasks.subtasks.tsr:id,name,kind,method',
        'workflow.tasks.subtasks.assignee:id,name',
        'workflow.tasks.subtasks.reworkedFrom:id,name',
        'workflow.tasks.subtasks.caseRequests',
        'workflow.template',
    );
    $workflow = $project->workflow;

    // LOD × area, applied once per project — JS multiplies it by each task's K
    // and employee factor to derive the live Actual h. Sidesteps a per-row
    // PHP→JS recompute on every save.
    $factor = app(FactorCalculator::class);
    $scheduler = app(TaskScheduler::class);
    $lodAreaFactor = $factor->lodFactor($project->lod ?? config('factors.lod.baseline'))
                   * $factor->areaFactor($project->area ?? config('factors.area.baseline'));

    $tsrs      = Tsr::with('eligibleUsers:id')->orderBy('kind')->orderBy('name')->get(['id', 'name', 'kind', 'method', 'expect_hours']);
    $employees = User::with('secondaryRoles')->orderBy('name')->get(['id', 'name', 'role']);
    $templates = WorkflowTemplate::where('is_active', true)->withCount('tasks')->orderBy('name')->get();

    // Map of tsr_id (string) → array of eligible user_ids (strings).
    // Empty array means "open to all" — the frontend treats that as no filter.
    $tsrEligibility = $tsrs->mapWithKeys(fn ($t) => [
        (string) $t->id => $t->eligibleUsers->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
    ]);

    // IDs cast to strings so they match HTML option values that x-model
    // compares against strictly. Integer 3 !== string "3" would otherwise
    // leave the <select> showing the placeholder on first paint.
    $taskRows = ($workflow?->tasks ?? collect())
        ->sortBy([['order','asc'], ['id','asc']])
        ->values()
        ->map(function ($t) use ($factor, $scheduler, $project) {
            $pending = $t->caseRequests->firstWhere('status', 'pending');
            return [
                'id'                     => $t->id,
                'order'                  => $t->order,
                'name'                   => $t->name,
                'reworked_from_name'     => $t->reworkedFrom?->tsr?->name ?? $t->reworkedFrom?->name,
                'tsr_id'                 => $t->tsr_id !== null ? (string) $t->tsr_id : '',
                'method'                 => $t->tsr?->method,
                'tsr_hours'              => $t->tsr?->expect_hours,
                'case'                   => $t->case ?? 'Normal',
                'pending_to_case'        => $pending?->to_case,
                'pending_reason'         => $pending?->reason,
                'status'                 => $t->status,
                'employee_status'        => $t->employee_status,
                'assigned_to'            => $t->assigned_to !== null ? (string) $t->assigned_to : '',
                'assignee_name'          => $t->assignee?->name,
                'assigned_date'          => optional($t->assigned_date)->format('Y-m-d'),
                // Cast off the decimal:2 string ("2.00") so the cell shows a
                // clean "2h" instead of "2.00". Keeps real fractions (2.5).
                'expected_hours'         => $t->expected_hours === null ? null : (float) $t->expected_hours,
                'employee_hours_factor'  => (float) ($t->employee_hours_factor ?? 1),
                // Actual h base: TSR real-effort hours (null → fall back to K).
                // client_factor = case × priority, applied on top of that base.
                'actual_base'            => ($ah = (float) ($t->tsr?->actual_hours ?? 0)) > 0 ? $ah : null,
                'client_factor'          => round($factor->caseFactor($t->case ?? 'Normal') * $factor->priorityFactor($project->priority ?? 'standard'), 4),
                // case alone — the Actual h fallback re-applies it on top of K
                // (K no longer carries case).
                'case_factor'            => round($factor->caseFactor($t->case ?? 'Normal'), 4),
                'client_expected_finish' => optional($t->client_expected_finish)->format('Y-m-d H:i'),
                'actual_expected_finish' => optional($t->actual_expected_finish)->format('Y-m-d H:i'),
                'delay_working_days'     => $t->delay_working_days,
                // R (manual override) + T (delay-to-task ratio) so the page
                // mirrors the sheet exactly. T is server-computed on first load
                // and recomputed client-side after a save (it isn't persisted).
                'manual_override_finish' => optional($t->manual_override_finish)->format('Y-m-d H:i'),
                'delay_to_task_ratio'    => $scheduler->delayToTaskRatio($t),
                'prerequisites'          => $t->prerequisites->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()->all(),
                'subtasks'               => $t->subtasks->map(function ($s) use ($factor, $t, $project) {
                    $subPending = $s->caseRequests->firstWhere('status', 'pending');
                    // Subtask Actual h reuses the same JS as main rows, so carry
                    // the same fields: its slice of the parent's real-effort base
                    // (or null → fallback to K × case), case alone for the
                    // fallback, case×priority for the actual-base path, and the
                    // parent's per-engineer factor.
                    $parentActualBase = ($pab = (float) ($t->tsr?->actual_hours ?? 0)) > 0 ? $pab : null;
                    $parentK          = (float) ($t->expected_hours ?? 0);
                    $subSlice         = (float) ($s->expected_hours ?? 0);
                    $subActualBase    = ($parentActualBase !== null && $parentK > 0)
                        ? round($parentActualBase * ($subSlice / $parentK), 4)
                        : null;
                    return [
                        'id'                 => $s->id,
                        'name'               => $s->name,
                        'order'              => $s->order,
                        'status'             => $s->status,
                        'employee_status'    => $s->employee_status,
                        'case'               => $s->case ?? 'Normal',
                        'reworked_from_id'   => $s->reworked_from_id,
                        'reworked_from_name' => $s->reworkedFrom?->name,
                        'pending_to_case'    => $subPending?->to_case,
                        'pending_reason'     => $subPending?->reason,
                        'assigned_to'        => $s->assigned_to !== null ? (string) $s->assigned_to : '',
                        'assignee_name'      => $s->assignee?->name,
                        'tsr_id'             => $s->tsr_id !== null ? (string) $s->tsr_id : '',
                        'tsr_name'           => $s->tsr?->name,
                        'method'             => $s->tsr?->method ?? $t->tsr?->method,
                        'assigned_date'      => optional($s->assigned_date)->format('Y-m-d'),
                        'expected_hours'     => $s->expected_hours === null ? null : (float) $s->expected_hours,
                        'actual_base'        => $subActualBase,
                        'client_factor'      => round($factor->caseFactor($s->case ?? 'Normal') * $factor->priorityFactor($project->priority ?? 'standard'), 4),
                        'case_factor'        => round($factor->caseFactor($s->case ?? 'Normal'), 4),
                        'employee_hours_factor' => (float) ($t->employee_hours_factor ?? 1),
                        // Subtasks are scheduled now — carry their own P/Q/R/S.
                        'client_expected_finish' => optional($s->client_expected_finish)->format('Y-m-d H:i'),
                        'actual_expected_finish' => optional($s->actual_expected_finish)->format('Y-m-d H:i'),
                        'manual_override_finish' => optional($s->manual_override_finish)->format('Y-m-d H:i'),
                        'delay_working_days'     => $s->delay_working_days,
                    ];
                })->values()->all(),
            ];
        });

    // Stringify user IDs too so option :value="u.id" produces a string
    // that matches row.assigned_to.
    $employees = $employees->map(fn ($u) => [
        'id'    => (string) $u->id,
        'name'  => $u->name,
        'role'  => $u->role,
        // Full role list (primary + secondary), lowercased — the assignee
        // picker filters by this so a PM who also wears the engineer hat is
        // pickable, matching the server's hasRole() check.
        'roles' => array_map('strtolower', $u->roleList()),
    ]);

    $tsrs = $tsrs->map(fn ($t) => [
        'id'                 => (string) $t->id,
        'name'               => $t->name,
        'method'             => $t->method,
        'kind'               => $t->kind,
        'expect_hours'       => $t->expect_hours,
        'eligible_user_ids'  => $t->eligibleUsers->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
    ]);

    // Expenses — Phase 8 MVP. Surfaced on the project detail so the
    // accountant can record fuel/transport against this project without
    // leaving the page. Read-gated to admin/PM/accountant; write-gated to
    // accountant only (matches the payments split).
    $canViewExpenses   = $me?->canViewExpenses()   ?? false;
    $canManageExpenses = $me?->canManageExpenses() ?? false;
    $expenseRows = $canViewExpenses
        ? $project->expenses()->with('createdBy:id,name')->get()->map(fn ($e) => [
            'id'               => $e->id,
            'category'         => $e->category,
            'amount'           => (float) $e->amount,
            'currency'         => $e->currency,
            'paid_at'          => optional($e->paid_at)->format('Y-m-d'),
            'paid_to'          => $e->paid_to,
            'reference_number' => $e->reference_number,
            'notes'            => $e->notes,
            'created_by'       => $e->createdBy?->name,
        ])->values()
        : collect();
    $expenseTotal = $expenseRows->sum('amount');
@endphp

<x-layout heading="{{ $project->name }}" subheading="{{ $project->client?->name ?? 'No client' }} · LOD {{ $project->lod }} · Area {{ (int) $project->area === -1 ? '—' : $project->area }}">

    <div class="mb-4 flex items-center gap-3 text-xs"
         x-data="{
             priority: @js($project->priority ?? 'standard'),
             address: @js($project->address ?? ''),
             saving: false,
             savingAddress: false,
             csrf() { return document.querySelector('meta[name=csrf-token]').content; },
             async save() {
                 this.saving = true;
                 try {
                     const res = await fetch('/projects/{{ $project->id }}', {
                         method: 'PATCH',
                         headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                         body: JSON.stringify({ priority: this.priority }),
                     });
                     if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'failed');
                     // Priority changes recompute client hours; LOD/area only shift the actual Q chain. Either way the server has new numbers — reload to pick them up.
                     location.reload();
                 } catch (e) { toast(e.message, 'error'); this.saving = false; }
             },
             async saveAddress() {
                 this.savingAddress = true;
                 try {
                     const res = await fetch('/projects/{{ $project->id }}', {
                         method: 'PATCH',
                         headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                         body: JSON.stringify({ address: this.address }),
                     });
                     if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'failed');
                     // Address is metadata only — no schedule recompute, so no reload needed.
                 } catch (e) { toast(e.message, 'error'); } finally { this.savingAddress = false; }
             }
         }">
        <a href="{{ route('projects.page') }}" class="text-slate-500 hover:text-slate-700">← All projects</a>
        <span class="text-slate-300">/</span>
        <span class="px-2 py-0.5 rounded-full uppercase tracking-wide
            @class([
                'bg-sky-100 text-sky-700'         => $project->status === 'in_progress',
                'bg-amber-100 text-amber-700'     => $project->status === 'waiting',
                'bg-emerald-100 text-emerald-700' => $project->status === 'done',
                'bg-yellow-100 text-yellow-700'  => $project->status === 'hold',
                'bg-slate-200 text-slate-700'    => $project->status === 'declined',
            ])">
            {{ str_replace('_',' ', $project->status) }}
        </span>

        {{-- Hold banner. When a project is paused, surface why and until when
             right next to the status pill — its tasks are locked until then. --}}
        @if($project->status === 'hold' && $project->hold_until)
            <span class="ml-1 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-yellow-100 text-yellow-800 text-[10px] uppercase tracking-wide ring-1 ring-yellow-200"
                  title="{{ $project->hold_reason }}">
                ⏸ on hold until {{ $project->hold_until->format('Y-m-d') }}
            </span>
        @endif

        {{-- Delivered-but-unpaid warning. Project marked done with a
             non-paid ledger is a real business state (waiting on the final
             instalment, etc.) but easy to forget — flag it inline so admin
             knows there's still money outstanding before they archive. --}}
        @if($project->status === 'done' && $project->financialStatus() !== 'paid' && $project->financialStatus() !== 'none')
            <span class="ml-1 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] uppercase tracking-wide ring-1 ring-amber-200"
                  title="Project marked done but the payment ledger is still pending. Check /payments-page.">
                <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                unpaid
            </span>
        @endif

        {{-- Priority compresses client-expected hours: standard 100% / priority 80% / critical 65%. --}}
        <span class="text-slate-300">/</span>
        <label class="inline-flex items-center gap-1.5 text-[10px] uppercase tracking-widest text-slate-500">
            Priority
            @if($canManageWorkflowStatus)
                <select x-model="priority" @change="save()" :disabled="saving"
                        :class="{
                            'bg-slate-100 text-slate-700 ring-slate-200':  priority === 'standard',
                            'bg-amber-100 text-amber-700 ring-amber-200':  priority === 'priority',
                            'bg-rose-100  text-rose-700  ring-rose-200':   priority === 'critical',
                        }"
                        class="text-[11px] font-medium pl-2 pr-1 py-0.5 rounded-full ring-1 cursor-pointer hover:brightness-95 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition disabled:opacity-50">
                    <option value="standard">standard · 100%</option>
                    <option value="priority">priority · 80%</option>
                    <option value="critical">critical · 65%</option>
                </select>
            @else
                <span class="text-[11px] font-medium px-2 py-0.5 rounded-full ring-1"
                      :class="{
                          'bg-slate-100 text-slate-700 ring-slate-200':  priority === 'standard',
                          'bg-amber-100 text-amber-700 ring-amber-200':  priority === 'priority',
                          'bg-rose-100  text-rose-700  ring-rose-200':   priority === 'critical',
                      }"
                      x-text="priority"></span>
            @endif
        </label>

        {{-- Project site address — metadata, moved here from the client. --}}
        <span class="text-slate-300">/</span>
        <label class="inline-flex items-center gap-1.5 text-slate-500">
            <svg class="h-3 w-3 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17.657 16.657L13.414 20.9a2 2 0 01-2.828 0l-4.243-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
            @if($canManageWorkflowStatus)
                <input x-model="address" @change="saveAddress()" :disabled="savingAddress"
                       placeholder="Site address"
                       class="text-[11px] font-medium px-2 py-0.5 rounded-full ring-1 ring-slate-200 bg-slate-50 text-slate-700 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition disabled:opacity-50 w-44">
            @else
                <span class="text-[11px] font-medium px-2 py-0.5 rounded-full ring-1 ring-slate-200 bg-slate-50 text-slate-700"
                      x-text="address || '—'"></span>
            @endif
        </label>
    </div>

    @if(! $workflow)
        {{-- Apply a workflow template --}}
        <div x-data="{ blank: false, name: '{{ $project->name }} — Main Workflow', error: '',
                       async applyTpl(id) {
                           try {
                               const res = await fetch(`/projects/{{ $project->id }}/apply-template`, {
                                   method: 'POST',
                                   headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                                   body: JSON.stringify({ template_id: id }),
                               });
                               if (!res.ok) throw new Error((await res.json()).message || 'failed');
                               location.reload();
                           } catch (e) { this.error = e.message; }
                       },
                       async createBlank() {
                           try {
                               const res = await fetch('/workflows', {
                                   method: 'POST',
                                   headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                                   body: JSON.stringify({ project_id: {{ $project->id }}, name: this.name }),
                               });
                               if (!res.ok) throw new Error((await res.json()).message || 'failed');
                               location.reload();
                           } catch (e) { this.error = e.message; }
                       } }"
             class="space-y-4">

            <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-6">
                <h2 class="text-base font-semibold mb-1">Apply a workflow template</h2>
                <p class="text-sm text-slate-500 mb-4">Pick a workflow and the project's tasks will be cloned from the template.</p>

                @if($templates->isEmpty())
                    <div class="text-sm text-slate-400 italic">No active templates. Visit <a class="text-sky-600 hover:underline" href="{{ route('templates.page') }}">Workflow Templates</a> to create one.</div>
                @else
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        @foreach($templates as $t)
                            <button @click="applyTpl({{ $t->id }})"
                                    class="text-left p-4 rounded-xl border border-slate-200 hover:border-sky-300 hover:bg-sky-50/40 transition group">
                                <div class="flex items-center justify-between mb-1">
                                    <span class="font-semibold">{{ $t->name }}</span>
                                </div>
                                <p class="text-xs text-slate-500 leading-snug">{{ $t->description ?? '—' }}</p>
                                <div class="text-[10px] uppercase tracking-wide text-slate-400 mt-3">
                                    {{ $t->tasks_count }} tasks
                                </div>
                                <div class="text-xs text-sky-600 mt-2 group-hover:underline">Apply this template →</div>
                            </button>
                        @endforeach
                    </div>
                @endif

                <div x-show="error" x-text="error" class="mt-3 text-xs text-rose-600"></div>
            </div>

            {{-- Blank fallback --}}
            <div class="text-center text-xs text-slate-500">
                <button @click="blank = !blank" class="hover:text-slate-700 underline">
                    or create a blank workflow
                </button>
            </div>

            <div x-show="blank" x-cloak x-transition class="bg-white rounded-xl border border-slate-200 shadow-sm p-6 max-w-md mx-auto">
                <div class="space-y-3">
                    <div>
                        <label class="text-xs text-slate-600">Workflow name</label>
                        <input x-model="name" class="mt-1 w-full text-sm border-slate-300 rounded-lg px-3 py-2">
                    </div>
                    <p class="text-[11px] text-slate-400">
                        Task order is set per task via prerequisites — there's no workflow-wide mode anymore.
                    </p>
                    <div class="flex gap-2 justify-end">
                        <button @click="blank = false" class="text-xs text-slate-500 hover:text-slate-700 px-3 py-1.5">Cancel</button>
                        <button @click="createBlank()" class="text-xs font-medium text-white bg-emerald-500 hover:bg-emerald-600 rounded-lg px-3 py-1.5">
                            Create blank workflow
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @else
        {{-- Workflow toolbar --}}
        <div class="flex items-center justify-between mb-3"
             x-data="workflowPanel({{ Js::from($taskRows) }}, {{ Js::from($tsrs) }}, {{ Js::from($employees) }}, {{ Js::from($tsrEligibility) }}, {{ $workflow->id }}, {{ $lodAreaFactor }})">
            <div class="text-sm">
                <span class="font-semibold">{{ $workflow->name }}</span>
                <span class="ml-2 px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide
                    @class([
                        'bg-emerald-100 text-emerald-700' => $workflow->status === 'completed',
                        'bg-amber-100 text-amber-700'    => $workflow->status === 'in_progress',
                        'bg-slate-100 text-slate-600'    => $workflow->status === 'pending',
                    ])">{{ str_replace('_',' ', $workflow->status) }}</span>
                @if($workflow->template)
                    <span class="ml-2 px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide bg-indigo-100 text-indigo-700">{{ $workflow->template->name }} template</span>
                @endif
                <span class="ml-2 text-xs text-slate-500">· prerequisite DAG</span>
            </div>
            <div class="flex items-center gap-2">
                @if($workflow->status === 'pending')
                    <button onclick="(async () => { await fetch('/workflows/{{ $workflow->id }}/start', { method: 'POST', headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }}); location.reload(); })()"
                            class="text-xs font-medium text-white bg-emerald-500 hover:bg-emerald-600 rounded-lg px-3 py-1.5">
                        ▶ Start workflow
                    </button>
                @endif
                @if($workflow->template_id)
                    {{-- Only show this hint when the workflow was actually
                         materialised from a template — otherwise it lies to
                         the user on blank workflows ("Structure managed in
                         template" when no template is attached). --}}
                    <a href="{{ route('templates.page') }}"
                       class="text-[11px] text-slate-500 hover:text-slate-700 inline-flex items-center gap-1"
                       title="The task list is owned by the workflow template — open Templates to add or remove tasks.">
                        <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                        Structure managed in template
                    </a>
                    @if($canManageWorkflowStatus)
                        {{-- Pulls any template tasks added after this workflow
                             was instantiated (templates are normally a one-shot
                             clone at apply-time). Non-destructive: only adds. --}}
                        <button type="button"
                                onclick="(async () => {
                                    const res = await fetch('/workflows/{{ $workflow->id }}/sync-template', {
                                        method: 'POST',
                                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }
                                    });
                                    if (!res.ok) { toast((await res.json().catch(() => ({}))).message || 'Sync failed.', 'error'); return; }
                                    const body = await res.json();
                                    const parts = [];
                                    if (body.added_count  > 0) parts.push(`added ${body.added_count} task(s): ${body.added.map(t => t.name).join(', ')}`);
                                    if (body.reordered    > 0) parts.push(`reordered ${body.reordered} task(s)`);
                                    if (body.edges_synced > 0) parts.push(`rewired ${body.edges_synced} prerequisite chain(s)`);
                                    if (body.kept_custom  > 0) parts.push(`kept ${body.kept_custom} custom task(s) at the end`);
                                    if (parts.length === 0) { toast('Already in sync — workflow already matches the template.', 'info'); return; }
                                    toast('Synced: ' + parts.join(' · '), 'success');
                                    location.reload();
                                })()"
                                class="text-[11px] font-medium text-indigo-700 hover:bg-indigo-50 rounded-lg px-2 py-1 inline-flex items-center gap-1"
                                title="Pull in any template tasks that were added after this workflow was created (non-destructive — only adds, never removes).">
                            <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                            Sync template
                        </button>
                    @endif
                @else
                    <span class="text-[11px] text-slate-400 italic">Blank workflow — apply a template from the Templates page to populate tasks.</span>
                @endif
            </div>

            {{-- The "add task to workflow" overlay is gone on purpose — the
                 project page mirrors the workflow but never structures it.
                 Tasks are added/removed only via the template. --}}
        </div>

        {{-- Tasks grid (separate Alpine instance to avoid nesting issues) --}}
        <div x-data="workflowPanel({{ Js::from($taskRows) }}, {{ Js::from($tsrs) }}, {{ Js::from($employees) }}, {{ Js::from($tsrEligibility) }}, {{ $workflow->id }}, {{ $lodAreaFactor }})">

            {{-- Case-request modal (engineers) --}}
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
                            <p class="text-xs text-slate-500" x-text="reqTask?.name"></p>
                        </div>
                        <button @click="closeRequest()" class="text-slate-400 hover:text-slate-700 p-1">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>
                    <div class="p-5 space-y-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1.5">Requested case <span class="text-rose-500">*</span></label>
                            <div class="grid grid-cols-2 gap-2">
                                <button @click.prevent="reqDraft.to_case = 'edit'" type="button"
                                        class="p-3 rounded-xl border-2 text-left transition"
                                        :class="reqDraft.to_case === 'edit' ? 'border-amber-400 bg-amber-50' : 'border-slate-200 hover:border-slate-300'">
                                    <div class="font-medium text-sm">edit</div>
                                    <div class="text-[10px] text-slate-500 mt-0.5">Minor edits · ~27% of base hours</div>
                                </button>
                                <button @click.prevent="reqDraft.to_case = 'redesign'" type="button"
                                        class="p-3 rounded-xl border-2 text-left transition"
                                        :class="reqDraft.to_case === 'redesign' ? 'border-rose-400 bg-rose-50' : 'border-slate-200 hover:border-slate-300'">
                                    <div class="font-medium text-sm">redesign</div>
                                    <div class="text-[10px] text-slate-500 mt-0.5">Significant rework · ~79% of base hours</div>
                                </button>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1.5">Reason <span class="text-rose-500">*</span></label>
                            <textarea x-model="reqDraft.reason" rows="4"
                                      placeholder="Explain why this task's scope changed (visible to admin/PM)…"
                                      class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition"></textarea>
                        </div>
                        <div x-show="reqError" x-text="reqError" class="text-xs text-rose-600 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2"></div>
                    </div>
                    <div class="px-5 py-4 border-t border-slate-100 bg-slate-50/50 flex justify-end gap-2">
                        <button @click="closeRequest()" class="text-sm text-slate-600 hover:text-slate-900 px-4 py-2">Cancel</button>
                        <button @click="submitRequest()"
                                :disabled="!reqDraft.to_case || !reqDraft.reason || reqDraft.reason.length < 5 || reqBusy"
                                class="text-sm font-semibold text-white bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500 disabled:opacity-50 hover:scale-[1.02] disabled:hover:scale-100 rounded-xl px-4 py-2 shadow-md transition">
                            <span x-show="!reqBusy">Send request</span>
                            <span x-show="reqBusy" x-cloak>Sending…</span>
                        </button>
                    </div>
                </div>
            </div>

            {{-- View tabs: Diagram / Tasks --}}
            <div class="flex items-center gap-1 mb-3 border-b border-slate-200">
                <button @click="view = 'diagram'"
                        :class="view === 'diagram' ? 'border-indigo-500 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'"
                        class="text-sm font-medium px-3 py-2 border-b-2 transition">
                    <span class="inline-flex items-center gap-1.5">
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h6M14 6h6M4 12h6M14 12h6M4 18h6M14 18h6"/></svg>
                        Diagram
                    </span>
                </button>
                <button @click="view = 'list'"
                        :class="view === 'list' ? 'border-indigo-500 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'"
                        class="text-sm font-medium px-3 py-2 border-b-2 transition">
                    <span class="inline-flex items-center gap-1.5">
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                        Main tasks
                        <span class="text-[10px] tabular-nums text-slate-400" x-text="`(${topLevel().length})`"></span>
                    </span>
                </button>
                <button @click="view = 'subs'"
                        :class="view === 'subs' ? 'border-indigo-500 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'"
                        class="text-sm font-medium px-3 py-2 border-b-2 transition">
                    <span class="inline-flex items-center gap-1.5">
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7M3 12h13"/></svg>
                        Subtasks
                        <span class="text-[10px] tabular-nums text-slate-400" x-text="`(${allSubtasks().length})`"></span>
                    </span>
                </button>
                <div class="flex-1"></div>
                <span class="text-[11px] text-slate-400 pr-2" title="Workflow gating is prerequisite-driven. The dependency edges per task decide what opens when.">Gating: <strong class="text-slate-600">prerequisite DAG</strong></span>
            </div>

            {{-- ============ Diagram view (top-down tree) ============ --}}
            <div x-show="view === 'diagram'" class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 mb-3">
                <template x-if="topLevel().length === 0">
                    <div class="text-center py-12 text-sm text-slate-400">
                        No tasks yet — switch to <strong>Main tasks</strong> and add one.
                    </div>
                </template>
                <template x-if="topLevel().length > 0">
                    <div class="flex flex-col items-center pb-2 overflow-x-auto w-full">

                        {{-- Start node --}}
                        <div class="flex flex-col items-center">
                            <div class="h-11 w-11 rounded-full bg-gradient-to-br from-emerald-400 to-teal-500 text-white flex items-center justify-center shadow-lg shadow-emerald-200/40">
                                <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 20 20"><path d="M4.5 4.5l11 5.5-11 5.5V4.5z"/></svg>
                            </div>
                            <span class="text-[10px] uppercase tracking-widest text-slate-400 mt-1.5">Start</span>
                        </div>

                        {{-- Layered DAG: matches the template page so admins
                             see the same fork/join structure they wired up on
                             /templates. Each "layer" is the longest-path
                             distance from any root prereq; tasks in the same
                             layer run in parallel. --}}
                        <template x-for="(layer, li) in layeredTasks()" :key="`layer-${li}`">
                            <div class="flex flex-col items-center w-full">

                                {{-- Connector trunk + fan when this layer has more than one card --}}
                                <div class="flex flex-col items-center" aria-hidden="true">
                                    <div class="h-6 w-px bg-slate-300"></div>
                                    <template x-if="layer.length > 1">
                                        <svg :viewBox="`0 0 ${Math.max(layer.length * 300, 300)} 28`"
                                             :style="`width: ${Math.max(layer.length * 300, 300)}px; height: 28px;`"
                                             fill="none" stroke="#cbd5e1" stroke-width="2">
                                            <line :x1="150" :y1="0" :x2="layer.length * 300 - 150" :y2="0" />
                                            <template x-for="(_, ci) in layer" :key="ci">
                                                <line :x1="150 + ci * 300" :y1="0" :x2="150 + ci * 300" :y2="28" />
                                            </template>
                                        </svg>
                                    </template>
                                </div>

                                {{-- Layer label --}}
                                <div class="text-[9px] uppercase tracking-[0.25em] text-slate-400 mb-2">
                                    Layer <span x-text="li + 1"></span>
                                    <span x-show="layer.length > 1" class="text-violet-600"> · parallel</span>
                                </div>

                                {{-- Cards in this layer side-by-side --}}
                                <div class="flex items-start justify-center gap-6">
                                    <template x-for="(phase, ci) in layer" :key="phase.id">
                                        <div class="flex flex-col items-center w-72 shrink-0">
                                            <div :class="`lift-in lift-in-${(ci % 5) + 1}`" class="w-full">
                                                <div class="relative bg-white rounded-2xl border-2 shadow-sm px-4 py-3 transition hover:shadow-lg hover:-translate-y-0.5"
                                                     :class="phaseRing(phase)">
                                                    <div class="absolute -top-3 -left-3 h-8 w-8 rounded-full bg-gradient-to-br from-indigo-500 via-violet-500 to-fuchsia-500 text-white flex items-center justify-center text-[12px] font-semibold shadow-md ring-2 ring-white">
                                                        <span x-text="phase.order ?? '?'"></span>
                                                    </div>
                                                    <div class="flex items-center gap-1.5 mb-1">
                                                        <span class="text-[9px] uppercase tracking-widest px-1.5 py-0.5 rounded-full"
                                                              :class="statusChip(phase.status)" x-text="phase.status"></span>
                                                        <span x-show="phase.method"
                                                              class="text-[9px] uppercase tracking-widest px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-600"
                                                              x-text="phase.method"></span>
                                                        <span x-show="phase.expected_hours" class="ml-auto text-[10px] tabular-nums text-slate-500">
                                                            <span x-text="phase.expected_hours"></span>h
                                                        </span>
                                                    </div>
                                                    <div class="text-sm font-semibold leading-tight" x-text="phase.name"></div>
                                                    <template x-if="phase.reworked_from_name">
                                                        <div class="text-[9px] uppercase tracking-widest text-violet-600 mt-0.5"
                                                             :title="`Rework (${phase.case}) of: ${phase.reworked_from_name}`">
                                                            ↻ rework of <span x-text="phase.reworked_from_name"></span>
                                                        </div>
                                                    </template>
                                                    <div class="text-[10px] text-slate-500 mt-0.5 truncate" x-text="phase.assignee_name ?? '—'"></div>

                                                    {{-- Upstream prereqs --}}
                                                    <template x-if="(phase.prerequisites ?? []).length > 0">
                                                        <div class="mt-1.5 flex flex-wrap items-center gap-1">
                                                            <span class="text-[9px] uppercase tracking-widest text-amber-700">↳ after</span>
                                                            <template x-for="p in phase.prerequisites" :key="p.id">
                                                                <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-50 text-amber-700 ring-1 ring-amber-200"
                                                                      x-text="p.name"></span>
                                                            </template>
                                                        </div>
                                                    </template>
                                                    <template x-if="(phase.prerequisites ?? []).length === 0">
                                                        <div class="mt-1.5 text-[10px] text-emerald-700">↳ entry · opens at start</div>
                                                    </template>

                                                    {{-- Downstream "→ unlocks" --}}
                                                    <template x-if="dependentsOfTask(phase.id).length > 0">
                                                        <div class="mt-1.5 flex flex-wrap items-center gap-1">
                                                            <span class="text-[9px] uppercase tracking-widest text-sky-700">→ unlocks</span>
                                                            <template x-for="d in dependentsOfTask(phase.id)" :key="d.id">
                                                                <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-sky-50 text-sky-700 ring-1 ring-sky-200"
                                                                      x-text="d.name"></span>
                                                            </template>
                                                        </div>
                                                    </template>

                                                    @if($canManageWorkflowStatus)
                                                        <div class="mt-2 flex items-center gap-1 pt-2 border-t border-slate-100">
                                                            <button x-show="phase.status === 'open'" @click="startTask(phase)"
                                                                    class="text-[10px] px-2 py-0.5 rounded bg-sky-50 text-sky-700 hover:bg-sky-100">Start</button>
                                                            <button x-show="phase.status !== 'done' && phase.status !== 'locked'"
                                                                    :disabled="pendingSubsOf(phase) > 0"
                                                                    @click="completeTask(phase)"
                                                                    class="text-[10px] px-2 py-0.5 rounded transition"
                                                                    :class="pendingSubsOf(phase) > 0
                                                                        ? 'bg-slate-50 text-slate-400 cursor-not-allowed'
                                                                        : 'bg-emerald-50 text-emerald-700 hover:bg-emerald-100'"
                                                                    :title="pendingSubsOf(phase) > 0
                                                                        ? `${pendingSubsOf(phase)} subtask(s) still open — finish them first.`
                                                                        : 'Approve phase'">
                                                                <span x-show="pendingSubsOf(phase) === 0">Approve phase</span>
                                                                <span x-show="pendingSubsOf(phase) > 0">
                                                                    <span x-text="pendingSubsOf(phase)"></span> subtask(s) left
                                                                </span>
                                                            </button>
                                                        </div>
                                                    @endif
                                                </div>
                                            </div>

                                            {{-- Subtask branch — auto-derived from the parent's subtasks list. --}}
                                            <template x-if="subtasksOf(phase).length > 0">
                                                <div class="relative mt-2 mb-1 self-start ml-6">
                                                    <div class="absolute left-0 top-0 bottom-2 w-px bg-slate-300" aria-hidden="true"></div>
                                                    <div class="text-[9px] uppercase tracking-widest text-slate-400 mb-1 pl-4">
                                                        Subtasks (<span x-text="subtasksOf(phase).length"></span>) ·
                                                        share <strong x-text="phase.expected_hours ? Math.round((phase.expected_hours / subtasksOf(phase).length) * 100) / 100 : '—'"></strong>h each
                                                    </div>
                                                    <div class="space-y-1.5 pl-4">
                                                        <template x-for="sub in subtasksOf(phase)" :key="sub.id">
                                                            <div class="relative">
                                                                <div class="absolute -left-4 top-2.5 w-4 h-px bg-slate-300" aria-hidden="true"></div>
                                                                <div class="bg-white rounded-lg border-2 px-2.5 py-1.5 text-[12px] shadow-sm w-60"
                                                                     :class="phaseRing(sub)">
                                                                    <div class="flex items-center justify-between gap-1.5">
                                                                        <span class="font-semibold truncate" x-text="sub.name"></span>
                                                                        <span class="shrink-0 text-[9px] uppercase tracking-widest px-1.5 py-0.5 rounded-full"
                                                                              :class="statusChip(sub.status)" x-text="sub.status"></span>
                                                                    </div>
                                                                    <div class="flex items-center justify-between text-[10px] text-slate-500 mt-0.5">
                                                                        <span x-text="sub.assignee_name ?? 'unassigned'"></span>
                                                                        <span x-show="sub.expected_hours != null" class="tabular-nums text-slate-400"
                                                                              :title="`Auto-sliced from phase: ${phase.expected_hours}h / ${subtasksOf(phase).length}`">
                                                                            <span x-text="sub.expected_hours"></span>h · auto
                                                                        </span>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>

                        {{-- Merge fan into Done when last layer is parallel --}}
                        <div class="flex flex-col items-center" aria-hidden="true">
                            <template x-if="layeredTasks().length > 0 && layeredTasks()[layeredTasks().length - 1].length > 1">
                                <svg :viewBox="`0 0 ${Math.max(layeredTasks()[layeredTasks().length-1].length * 300, 300)} 28`"
                                     :style="`width: ${Math.max(layeredTasks()[layeredTasks().length-1].length * 300, 300)}px; height: 28px; margin-top: 4px;`"
                                     fill="none" stroke="#cbd5e1" stroke-width="2">
                                    <template x-for="(_, ci) in layeredTasks()[layeredTasks().length-1]" :key="ci">
                                        <line :x1="150 + ci * 300" :y1="0" :x2="150 + ci * 300" :y2="28" />
                                    </template>
                                    <line :x1="150" :y1="28" :x2="layeredTasks()[layeredTasks().length-1].length * 300 - 150" :y2="28" />
                                </svg>
                            </template>
                            <div class="h-6 w-px bg-slate-300"></div>
                        </div>

                        {{-- Done node --}}
                        <div class="flex flex-col items-center">
                            <div class="h-11 w-11 rounded-full bg-gradient-to-br from-indigo-500 via-violet-500 to-fuchsia-500 text-white flex items-center justify-center shadow-lg shadow-violet-300/40">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            </div>
                            <span class="text-[10px] uppercase tracking-widest text-slate-400 mt-1.5">Done</span>
                        </div>

                        <div class="mt-4 text-[11px] text-slate-400 text-center max-w-md">
                            Layers reflect the DAG (same shape as the template diagram) · subtasks come from the TSR catalog and split the phase's hours equally.
                        </div>
                    </div>
                </template>
            </div>

            {{-- Subtasks are no longer added manually — they materialize from
                 the TSR catalog when a main task is added to the workflow. --}}

            <div x-show="view === 'list'" class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-3 py-2 text-left w-12">#</th>
                            <th class="px-3 py-2 text-left">Task</th>
                            <th class="px-3 py-2 text-left">Method</th>
                            <th class="px-3 py-2 text-left">Case</th>
                            <th class="px-3 py-2 text-left" title="Workflow status — admin/PM only">Workflow</th>
                            <th class="px-3 py-2 text-left" title="Assignee's personal progress (informational; doesn't advance the workflow)">My status</th>
                            <th class="px-3 py-2 text-left">Assignee</th>
                            <th class="px-3 py-2 text-left">Assigned</th>
                            <th class="px-3 py-2 text-right" title="Client-promised hours (K) = TSR base × case × priority. Editable.">Client h</th>
                            <th class="px-3 py-2 text-right" title="Actual hours = Client h × LOD × area × employee factor. Read-only.">Actual h</th>
                            <th class="px-3 py-2 text-left">Client expec.</th>
                            <th class="px-3 py-2 text-left">Expected</th>
                            <th class="px-3 py-2 text-right" title="Delay to client: working days between P and (R || Q), shown as percentage where 1 working day = 100%.">S · Delay (client)</th>
                            <th class="px-3 py-2 text-right" title="Delay to task: (R − Q) calendar days × workday hours ÷ K. Skipped for Client Meetings or undelivered tasks.">T · Delay (task)</th>
                            <th class="px-3 py-2 w-32"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in topLevel()" :key="row.id">
                            <tr class="border-t border-slate-100"
                                :class="row._saving && 'opacity-60'">
                                <td class="px-3 py-1.5 text-slate-400 tabular-nums" x-text="row.order"></td>
                                <td class="px-3 py-1.5 font-medium">
                                    <div class="flex items-center gap-1.5">
                                        <span x-text="row.name"></span>
                                        {{-- Rework spawned by an approved edit/redesign case request. --}}
                                        <template x-if="row.reworked_from_name">
                                            <span class="text-[9px] uppercase tracking-widest px-1.5 py-0.5 rounded-full bg-violet-50 text-violet-700"
                                                  :title="`Rework (${row.case}) of: ${row.reworked_from_name}`">
                                                ↻ rework of <span x-text="row.reworked_from_name"></span>
                                            </span>
                                        </template>
                                        <template x-if="subtasksOf(row).length > 0">
                                            <a @click.prevent="view = 'subs'; jumpToParent = row.id" href="#"
                                               class="text-[9px] uppercase tracking-widest px-1.5 py-0.5 rounded-full bg-violet-50 text-violet-700 hover:bg-violet-100"
                                               :title="`${subtasksOf(row).length} subtask(s) — open Subtasks tab`">
                                                phase · <span x-text="subtasksOf(row).length"></span>
                                            </a>
                                        </template>
                                    </div>
                                </td>
                                <td class="px-3 py-1.5 text-slate-500" x-text="row.method ?? '—'"></td>
                                <td class="px-3 py-1.5">
                                    @if($canEditCaseDirectly)
                                        <div class="flex items-center gap-1.5">
                                            <div class="relative inline-block">
                                                <select x-model="row.case" @change="applyCase(row, false)"
                                                        x-init="$nextTick(() => { $el.value = row.case })"
                                                        title="Pick edit/redesign to spawn a rework task (the original is kept)."
                                                        :class="{
                                                            'bg-slate-100 text-slate-700 ring-slate-200': row.case === 'Normal',
                                                            'bg-amber-100 text-amber-700 ring-amber-200': row.case === 'edit',
                                                            'bg-rose-100  text-rose-700  ring-rose-200':  row.case === 'redesign',
                                                        }"
                                                        class="appearance-none cursor-pointer text-[11px] font-medium pl-2.5 pr-6 py-0.5 rounded-full ring-1 hover:brightness-95 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition">
                                                    <option>Normal</option><option>edit</option><option>redesign</option>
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
                                            {{-- Pending engineer request, with reason on hover. Decisioned on /approvals. --}}
                                            <template x-if="row.pending_to_case">
                                                <a href="{{ route('approvals.page') }}"
                                                   :title="`Requested ${row.pending_to_case} — reason: ${row.pending_reason || '(none)'}`"
                                                   class="text-[9px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 hover:bg-amber-200 transition">
                                                    pending: <span x-text="row.pending_to_case"></span>
                                                </a>
                                            </template>
                                        </div>
                                    @else
                                        {{-- Engineers see the case read-only — admin/PM set it. --}}
                                        <span class="text-xs" x-text="row.case"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    <span class="inline-block px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide bg-slate-100 text-slate-600" x-text="row.status"></span>
                                </td>
                                <td class="px-3 py-1.5">
                                    @if($canManageWorkflowStatus)
                                        <select x-model="row.employee_status" @change="save(row, 'employee_status')"
                                                x-init="$nextTick(() => { $el.value = row.employee_status })"
                                                :class="{
                                                    'bg-slate-100 text-slate-700 ring-slate-200': row.employee_status === 'to_do',
                                                    'bg-amber-100 text-amber-700 ring-amber-200': row.employee_status === 'in_progress',
                                                    'bg-emerald-100 text-emerald-700 ring-emerald-200': row.employee_status === 'done',
                                                }"
                                                class="appearance-none cursor-pointer text-[11px] font-medium pl-2.5 pr-6 py-0.5 rounded-full ring-1 hover:brightness-95 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition">
                                            <option value="to_do">To do</option>
                                            <option value="in_progress">In progress</option>
                                            <option value="done">Done</option>
                                        </select>
                                    @else
                                        {{-- x-show (CSS toggle) not x-if (DOM teardown) so the
                                             @change handler is guaranteed to fire when an
                                             engineer flips their own row to "Done". Hidden when
                                             the task is `locked` — the workflow hasn't opened it
                                             yet, so the engineer can't start work. --}}
                                        <select x-show="String(row.assigned_to) === String({{ (int) $me?->id }}) && row.employee_status !== 'done' && row.status !== 'locked'"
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
                                        <span x-show="String(row.assigned_to) === String({{ (int) $me?->id }}) && row.status === 'locked'"
                                              class="inline-flex items-center gap-1 text-[11px] font-medium px-2 py-0.5 rounded-full bg-slate-100 text-slate-500 ring-1 ring-slate-200"
                                              title="Prerequisites must finish before you can start this task.">
                                            <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 11V7a5 5 0 0110 0v4M5 11h14v10H5V11z"/></svg>
                                            Locked
                                        </span>
                                        <span x-show="String(row.assigned_to) === String({{ (int) $me?->id }}) && row.employee_status === 'done' && row.status !== 'locked'"
                                              class="inline-flex items-center gap-1 text-[11px] font-medium px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 ring-1 ring-emerald-200"
                                              title="You marked this done. Request an edit/redesign to reopen.">
                                            <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                            Done · locked
                                        </span>
                                        <span x-show="String(row.assigned_to) !== String({{ (int) $me?->id }})"
                                              class="inline-block px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide bg-slate-50 text-slate-500" x-text="row.employee_status"></span>
                                    @endif
                                </td>
                                <td class="px-3 py-1.5">
                                    {{-- A phase with subtasks isn't assigned to one engineer —
                                         assignment lives on the subtasks. --}}
                                    <template x-if="subtasksOf(row).length > 0">
                                        <span class="text-[11px] text-slate-400 italic" title="This phase has subtasks — assignment is per subtask (Subtasks tab).">per subtask</span>
                                    </template>
                                    <template x-if="subtasksOf(row).length === 0">
                                        @if($canManageWorkflowStatus)
                                            <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                                    x-model="row.assigned_to"
                                                    x-init="$nextTick(() => { $el.value = row.assigned_to })"
                                                    @change="save(row, 'assigned_to')">
                                                <option value="">— Unassigned —</option>
                                                <template x-for="u in eligibleFor(row.tsr_id, row.assigned_to)" :key="u.id">
                                                    <option :value="u.id" x-text="u.name"></option>
                                                </template>
                                            </select>
                                        @else
                                            <span class="text-slate-700" x-text="row.assignee_name ?? '—'"></span>
                                        @endif
                                    </template>
                                </td>
                                <td class="px-3 py-1.5">
                                    <input type="date" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                           x-model="row.assigned_date" @change="save(row, 'assigned_date')">
                                </td>
                                <td class="px-3 py-1.5 text-right whitespace-nowrap">
                                    <input type="number" step="0.25" min="0"
                                           class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-14 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                           x-model.number="row.expected_hours" @change="save(row, 'expected_hours')">
                                    <span x-show="row.expected_hours !== null && row.expected_hours !== ''" class="text-slate-400">h</span>
                                </td>
                                <td class="px-3 py-1.5 text-right tabular-nums text-slate-500"
                                    :title="`K (${row.expected_hours ?? '—'}h) × LOD·area (${lodAreaFactor.toFixed(2)}) × employee (${(row.employee_hours_factor ?? 1).toFixed(2)})`">
                                    <template x-if="actualHours(row) !== null">
                                        <span><span x-text="actualHours(row)"></span>h</span>
                                    </template>
                                    <span x-show="actualHours(row) === null" class="text-slate-400">—</span>
                                </td>
                                <td class="px-3 py-1.5 text-slate-500 tabular-nums" x-text="row.client_expected_finish ?? '—'"></td>
                                <td class="px-3 py-1.5 tabular-nums" x-text="row.actual_expected_finish ?? '—'"></td>
                                {{-- S: delay to client — formatted as % where 1 working day = 100% (mirrors the sheet). --}}
                                <td class="px-3 py-1.5 text-right tabular-nums">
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
                                <td class="px-3 py-1.5 text-right tabular-nums">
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
                                <td class="px-3 py-1.5 text-right">
                                    @if($canManageWorkflowStatus)
                                        <button x-show="row.status === 'open'" @click="startTask(row)"
                                                class="text-xs px-2 py-0.5 text-sky-600 hover:underline">Start</button>
                                        <button x-show="row.status !== 'done'" @click="completeTask(row)"
                                                class="text-xs px-2 py-0.5 text-emerald-600 hover:underline">Approve</button>
                                    @endif
                                </td>
                            </tr>
                        </template>
                        <tr x-show="rows.length === 0">
                            <td colspan="15" class="py-12 text-center text-slate-400">
                                No tasks yet — add them on the
                                <a href="{{ route('templates.page') }}" class="text-indigo-600 hover:underline">workflow template</a>.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            {{-- ============ Subtasks tab (dedicated table) ============ --}}
            <div x-show="view === 'subs'" class="space-y-4">
                <template x-if="allSubtasks().length === 0">
                    <div class="bg-white rounded-xl border border-dashed border-slate-300 py-12 text-center text-sm text-slate-400">
                        No subtasks on this workflow. Subtasks come from the <a href="{{ route('tsr.page') }}" class="text-indigo-600 hover:underline">TSR catalog</a> automatically — register subtask TSRs under a main TSR and they'll appear here when that task is used.
                    </div>
                </template>

                {{-- One small table per parent main task — so the root task
                     is the heading and its subtasks live in their own table. --}}
                <template x-for="phase in topLevel().filter(t => subtasksOf(t).length > 0)" :key="phase.id">
                    <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden"
                         :class="jumpToParent === phase.id ? 'ring-2 ring-indigo-300' : ''">
                        <div class="px-4 py-3 bg-slate-50 border-b border-slate-200 flex items-center gap-3">
                            <span class="text-[10px] uppercase tracking-widest text-slate-400">Main task</span>
                            <span class="font-semibold" x-text="phase.name"></span>
                            <span class="text-[10px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-600" x-text="phase.status"></span>
                            <span x-show="phase.expected_hours" class="text-[11px] text-slate-500 tabular-nums">
                                <span x-text="phase.expected_hours"></span>h total · share
                                <strong x-text="(phase.expected_hours / subtasksOf(phase).length).toFixed(2)"></strong>h each
                            </span>
                            <span class="ml-auto text-[10px] uppercase tracking-widest text-slate-400" title="Subtasks are defined in the TSR catalog. Register subtask TSRs under a main TSR to add more.">from TSR catalog</span>
                        </div>
                        <table class="w-full text-sm">
                            <thead class="bg-white text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="px-3 py-2 text-left w-12">#</th>
                                    <th class="px-3 py-2 text-left">Subtask</th>
                                    <th class="px-3 py-2 text-left" title="Scope: Normal · edit · redesign. Admin/PM set it; it scales Actual h / KPI, not Client h.">Case</th>
                                    <th class="px-3 py-2 text-left">Workflow</th>
                                    <th class="px-3 py-2 text-left">My status</th>
                                    <th class="px-3 py-2 text-left">Assignee</th>
                                    <th class="px-3 py-2 text-left">Assigned</th>
                                    <th class="px-3 py-2 text-right" title="Client h = the subtask's slice of the phase's billed hours (TSR × priority).">Client h</th>
                                    <th class="px-3 py-2 text-right" title="Actual h = Client h × case × LOD × area × employee factor.">Actual h</th>
                                    <th class="px-3 py-2 text-left">Client expec.</th>
                                    <th class="px-3 py-2 text-left">Expected</th>
                                    <th class="px-3 py-2 text-left">R · Override</th>
                                    <th class="px-3 py-2 text-right" title="Delay to client: working days between P and (R || Q).">S · Delay (client)</th>
                                    <th class="px-3 py-2 text-right" title="Delay to task: (R − Q) calendar days × workday hours ÷ Client h.">T · Delay (task)</th>
                                    <th class="px-3 py-2 w-24"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="sub in subtasksOf(phase)" :key="sub.id">
                                    <tr class="border-t border-slate-100">
                                        <td class="px-3 py-1.5 text-slate-400 tabular-nums" x-text="sub.order"></td>
                                        <td class="px-3 py-1.5 font-medium">
                                            <span x-text="sub.name"></span>
                                            <template x-if="sub.reworked_from_name">
                                                <span class="ml-1 align-middle text-[9px] uppercase tracking-wide px-1 py-0.5 rounded bg-rose-50 text-rose-600"
                                                      :title="`Rework (${sub.case}) of: ${sub.reworked_from_name}`">↻ <span x-text="sub.case"></span></span>
                                            </template>
                                        </td>
                                        {{-- Case: admin/PM set the subtask's scope directly (in place). --}}
                                        <td class="px-3 py-1.5">
                                            @if($canManageWorkflowStatus)
                                                <select x-model="sub.case" @change="applyCase(sub, true)"
                                                        x-init="$nextTick(() => { $el.value = sub.case })"
                                                        title="Pick edit/redesign to spawn a rework subtask (the original is kept)."
                                                        :class="{
                                                            'bg-slate-100 text-slate-700 ring-slate-200': sub.case === 'Normal',
                                                            'bg-amber-100 text-amber-700 ring-amber-200': sub.case === 'edit',
                                                            'bg-rose-100  text-rose-700  ring-rose-200':  sub.case === 'redesign',
                                                        }"
                                                        class="appearance-none cursor-pointer text-[11px] font-medium pl-2.5 pr-6 py-0.5 rounded-full ring-1 hover:brightness-95 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition">
                                                    <option>Normal</option><option>edit</option><option>redesign</option>
                                                </select>
                                            @else
                                                <span class="text-xs" x-text="sub.case"></span>
                                            @endif
                                        </td>
                                        <td class="px-3 py-1.5">
                                            <span class="inline-block px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide bg-slate-100 text-slate-600" x-text="sub.status"></span>
                                        </td>
                                        <td class="px-3 py-1.5">
                                            @if($canManageWorkflowStatus)
                                                <select x-model="sub.employee_status" @change="saveSub(sub, 'employee_status')"
                                                        x-init="$nextTick(() => { $el.value = sub.employee_status })"
                                                        :class="{
                                                            'bg-slate-100 text-slate-700 ring-slate-200': sub.employee_status === 'to_do',
                                                            'bg-amber-100 text-amber-700 ring-amber-200': sub.employee_status === 'in_progress',
                                                            'bg-emerald-100 text-emerald-700 ring-emerald-200': sub.employee_status === 'done',
                                                        }"
                                                        class="appearance-none cursor-pointer text-[11px] font-medium pl-2.5 pr-6 py-0.5 rounded-full ring-1 hover:brightness-95 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition">
                                                    <option value="to_do">To do</option>
                                                    <option value="in_progress">In progress</option>
                                                    <option value="done">Done</option>
                                                </select>
                                            @else
                                                {{-- x-show so the @change listener stays bound when
                                                     the engineer flips to "Done" (x-if would tear
                                                     down the select before @change can fire).
                                                     Locked subtasks can't be touched — the parent
                                                     task hasn't opened them yet. --}}
                                                <select x-show="String(sub.assigned_to) === String({{ (int) $me?->id }}) && sub.employee_status !== 'done' && sub.status !== 'locked'"
                                                        x-model="sub.employee_status" @change="saveSub(sub, 'employee_status')"
                                                        x-init="$nextTick(() => { $el.value = sub.employee_status })"
                                                        class="appearance-none cursor-pointer text-[11px] font-medium pl-2.5 pr-6 py-0.5 rounded-full ring-1 hover:brightness-95 focus:ring-2 focus:ring-indigo-400 focus:outline-none transition">
                                                    <option value="to_do">To do</option>
                                                    <option value="in_progress">In progress</option>
                                                    <option value="done">Done</option>
                                                </select>
                                                <span x-show="String(sub.assigned_to) === String({{ (int) $me?->id }}) && sub.status === 'locked'"
                                                      class="inline-flex items-center gap-1 text-[11px] font-medium px-2 py-0.5 rounded-full bg-slate-100 text-slate-500 ring-1 ring-slate-200"
                                                      title="Parent task hasn't opened yet.">
                                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 11V7a5 5 0 0110 0v4M5 11h14v10H5V11z"/></svg>
                                                    Locked
                                                </span>
                                                <span x-show="!(String(sub.assigned_to) === String({{ (int) $me?->id }})) || (sub.employee_status === 'done' && sub.status !== 'locked')"
                                                      class="inline-block px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide bg-slate-50 text-slate-500" x-text="sub.employee_status"></span>
                                            @endif
                                        </td>
                                        <td class="px-3 py-1.5">
                                            @if($canManageWorkflowStatus)
                                                {{-- Only engineers eligible on the subtask's TSR show
                                                     here. If the saved assignee isn't eligible (e.g.
                                                     TSR eligibility was tightened later), they're
                                                     still shown with a "(not eligible)" marker. --}}
                                                <select x-model="sub.assigned_to" @change="saveSub(sub, 'assigned_to')"
                                                        x-init="$nextTick(() => { $el.value = sub.assigned_to })"
                                                        class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none">
                                                    <option value="">— Unassigned —</option>
                                                    <template x-for="u in eligibleFor(sub.tsr_id, sub.assigned_to)" :key="u.id">
                                                        <option :value="u.id" x-text="u.name"></option>
                                                    </template>
                                                </select>
                                            @else
                                                <span class="text-slate-600" x-text="sub.assignee_name ?? '—'"></span>
                                            @endif
                                        </td>
                                        {{-- Assigned (J): the subtask's start date — drives P. --}}
                                        <td class="px-3 py-1.5">
                                            @if($canManageWorkflowStatus)
                                                <input type="date" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded text-[12px] focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                                       x-model="sub.assigned_date" @change="saveSub(sub, 'assigned_date')">
                                            @else
                                                <span class="text-slate-500 text-[12px] tabular-nums" x-text="sub.assigned_date ?? '—'"></span>
                                            @endif
                                        </td>
                                        {{-- Client h: the subtask's slice of the phase's billed hours. --}}
                                        <td class="px-3 py-1.5 text-right tabular-nums">
                                            <span x-text="sub.expected_hours ?? '—'"></span>
                                            <span class="text-[10px] text-slate-400 ml-0.5" title="Auto-sliced from the phase's Client h">auto</span>
                                        </td>
                                        {{-- Actual h: real effort (carries the case factor). --}}
                                        <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">
                                            <template x-if="actualHours(sub) !== null">
                                                <span><span x-text="actualHours(sub)"></span>h</span>
                                            </template>
                                            <span x-show="actualHours(sub) === null" class="text-slate-400">—</span>
                                        </td>
                                        {{-- P: client expected (computed) --}}
                                        <td class="px-3 py-1.5 text-slate-500 text-[12px] tabular-nums" x-text="sub.client_expected_finish ?? '—'"></td>
                                        {{-- Q: engineer-actual expected (computed) --}}
                                        <td class="px-3 py-1.5 text-[12px] tabular-nums" x-text="sub.actual_expected_finish ?? '—'"></td>
                                        {{-- R: manual override (admin/PM); auto-stamps on completion --}}
                                        <td class="px-3 py-1.5">
                                            @if($canManageWorkflowStatus)
                                                <input type="datetime-local" class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded text-[11px] w-40 focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                                       :value="sub.manual_override_finish ? sub.manual_override_finish.replace(' ', 'T') : ''"
                                                       @change="sub.manual_override_finish = $event.target.value.replace('T',' '); saveSub(sub, 'manual_override_finish')">
                                            @else
                                                <span class="text-slate-400 text-[12px]" x-text="sub.manual_override_finish ?? '—'"></span>
                                            @endif
                                        </td>
                                        {{-- S: delay to client (working days) --}}
                                        <td class="px-3 py-1.5 text-right tabular-nums">
                                            <span x-show="sub.delay_working_days !== null && sub.delay_working_days !== undefined" x-text="formatDelayDays(sub.delay_working_days)"></span>
                                            <span x-show="sub.delay_working_days === null || sub.delay_working_days === undefined" class="text-slate-400">—</span>
                                        </td>
                                        {{-- T: delay to task (live ratio) --}}
                                        <td class="px-3 py-1.5 text-right tabular-nums" x-text="formatPct(computeDelayToTask(sub))"></td>
                                        <td class="px-3 py-1.5 text-right">
                                            @if($canManageWorkflowStatus)
                                                <button x-show="sub.status !== 'done'" @click="completeSubtask(sub)"
                                                        class="text-xs px-2 py-0.5 text-emerald-600 hover:underline">Approve</button>
                                            @endif
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </template>
            </div>
        </div>
    @endif

    {{-- Payments ledger lives only on /payments-page (accountant's workspace).
         Project detail intentionally does NOT render it so engineers / PMs
         opening a project don't see financial figures by default. --}}

    {{-- ============ Expenses (Phase 8 MVP) ============
         Money OUT for this specific project — fuel, taxi, site-visit cost.
         Same access pattern as payments: admin/PM/accountant read; only the
         accountant writes. We embed it on project-detail (not a standalone
         /expenses page) because each row is project-tied and the accountant
         is usually here when they record a reimbursement. --}}
    @if($canViewExpenses)
    <section class="mt-6"
             x-data="projectExpenses({{ Js::from($expenseRows) }}, {{ Js::from($canManageExpenses) }}, {{ $project->id }})">
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
            <header class="px-5 py-4 border-b border-slate-100 flex items-center gap-3 flex-wrap">
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2">
                        <div class="h-8 w-8 rounded-xl bg-rose-100 text-rose-700 flex items-center justify-center">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m3 4h10a2 2 0 002-2v-6a2 2 0 00-2-2h-10a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                        </div>
                        <div>
                            <h3 class="text-base font-semibold text-slate-800">Expenses</h3>
                            <p class="text-xs text-slate-500">Project-tied money out — fuel, transport, supplier receipts.</p>
                        </div>
                    </div>
                </div>
                <div class="text-right">
                    <div class="text-[10px] uppercase tracking-widest text-slate-500">Total spent</div>
                    <div class="text-lg font-bold tabular-nums text-rose-700">
                        <span x-text="fmt(totalSpent())"></span>
                        <span class="text-xs font-normal text-rose-500">OMR</span>
                    </div>
                </div>
            </header>

            {{-- Existing rows --}}
            <div class="p-4 space-y-2.5">
                <template x-if="rows.length === 0">
                    <div class="text-center py-10 bg-slate-50 border border-dashed border-slate-200 rounded-2xl">
                        <div class="text-sm font-medium text-slate-600">No expenses recorded yet.</div>
                        <div class="text-xs text-slate-400 mt-1">
                            <span x-show="canManage">Add the first one below.</span>
                            <span x-show="!canManage">The accountant hasn't logged anything for this project.</span>
                        </div>
                    </div>
                </template>

                <template x-for="row in rows" :key="row.id">
                    <article class="rounded-2xl border border-slate-200 bg-white flex items-stretch hover:border-slate-300 hover:shadow-sm transition"
                             :class="row._saving && 'opacity-60'">
                        <div class="w-1.5 shrink-0"
                             :class="row.category === 'transport' ? 'bg-amber-400' : 'bg-slate-400'"></div>
                        <div class="flex-1 p-3.5 flex items-start gap-4 flex-wrap">
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="text-[10px] uppercase font-semibold px-2 py-0.5 rounded-full"
                                          :class="row.category === 'transport' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-700'"
                                          x-text="row.category"></span>
                                    <span class="font-medium text-sm text-slate-800" x-text="row.paid_to || '—'"></span>
                                </div>
                                <div class="mt-1.5 flex items-center gap-3 text-[11px] text-slate-500 flex-wrap">
                                    <span class="inline-flex items-center gap-1" title="Paid on">
                                        <svg class="h-3 w-3 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                        <span x-text="row.paid_at"></span>
                                    </span>
                                    <template x-if="row.reference_number">
                                        <span class="inline-flex items-center gap-1" title="Reference">
                                            <svg class="h-3 w-3 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                                            ref <span x-text="row.reference_number"></span>
                                        </span>
                                    </template>
                                    <template x-if="row.created_by">
                                        <span class="inline-flex items-center gap-1" title="Recorded by">
                                            <svg class="h-3 w-3 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16 11a4 4 0 10-8 0 4 4 0 008 0zM4 21a8 8 0 0116 0"/></svg>
                                            <span x-text="row.created_by"></span>
                                        </span>
                                    </template>
                                </div>
                                <template x-if="row.notes">
                                    <p class="mt-1.5 text-[11px] text-slate-500 italic line-clamp-2" x-text="row.notes"></p>
                                </template>
                            </div>
                            <div class="text-right shrink-0">
                                <div class="text-[10px] uppercase tracking-widest text-slate-500">Amount</div>
                                <div class="text-sm font-bold tabular-nums text-rose-700">
                                    −<span x-text="fmt(row.amount)"></span>
                                    <span class="text-[10px] font-normal text-slate-400" x-text="row.currency"></span>
                                </div>
                            </div>
                            <div x-show="canManage" class="flex items-center gap-1 shrink-0">
                                <button @click="remove(row)" class="text-slate-400 hover:text-rose-600 p-1.5 rounded-lg hover:bg-rose-50 transition" title="Delete expense">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                </button>
                            </div>
                        </div>
                    </article>
                </template>
            </div>

            {{-- Add form — accountant only --}}
            <div x-show="canManage" class="border-t border-slate-200 bg-slate-50/60 px-5 py-4">
                <div class="text-[10px] uppercase tracking-widest text-slate-500 font-semibold mb-3">Add new expense</div>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Category <span class="text-rose-500">*</span></label>
                        <select x-model="draft.category"
                                class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                            <option value="transport">transport (fuel / taxi / site visit)</option>
                            <option value="other">other</option>
                        </select>
                        <p class="text-[10px] text-slate-400 mt-1">What kind of expense.</p>
                    </div>
                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Amount (OMR) <span class="text-rose-500">*</span></label>
                        <input type="number" step="0.01" min="0.01" x-model.number="draft.amount" placeholder="0.00"
                               class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 text-right tabular-nums focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                        <p class="text-[10px] text-slate-400 mt-1">Total paid out.</p>
                    </div>
                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Paid on <span class="text-rose-500">*</span></label>
                        <input type="date" x-model="draft.paid_at"
                               class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                        <p class="text-[10px] text-slate-400 mt-1">When the money went out.</p>
                    </div>
                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Paid to</label>
                        <input x-model="draft.paid_to" placeholder="e.g. Ahmed (fuel)"
                               class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                        <p class="text-[10px] text-slate-400 mt-1">Employee or vendor name.</p>
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 mt-3">
                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Reference number</label>
                        <input x-model="draft.reference_number" placeholder="invoice / receipt #"
                               class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                        <p class="text-[10px] text-slate-400 mt-1">Receipt or invoice number.</p>
                    </div>
                    <div class="lg:col-span-2">
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">Notes</label>
                        <input x-model="draft.notes" placeholder="e.g. Site visit on 2026-05-20 — fuel reimbursement"
                               class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-rose-400 focus:border-rose-400">
                        <p class="text-[10px] text-slate-400 mt-1">Free-text context for the audit log.</p>
                    </div>
                </div>
                <div class="flex justify-end mt-3">
                    <button @click="add()"
                            :disabled="!draft.amount || !draft.paid_at"
                            class="text-xs font-semibold text-white bg-rose-500 hover:bg-rose-600 disabled:opacity-50 disabled:hover:bg-rose-500 rounded-lg px-4 py-2 shadow-sm transition">
                        + Add expense
                    </button>
                </div>
            </div>
        </div>

        <script>
        function projectExpenses(initial, canManage, projectId) {
            return {
                rows: initial.map(r => ({ ...r, _saving: false })),
                canManage: !!canManage,
                projectId,
                draft: { category: 'transport', amount: null, paid_at: new Date().toISOString().slice(0, 10), paid_to: '', reference_number: '', notes: '' },
                csrf() { return document.querySelector('meta[name=csrf-token]').content; },
                fmt(n) { return Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
                totalSpent() { return this.rows.reduce((s, r) => s + Number(r.amount || 0), 0); },

                async add() {
                    try {
                        const res = await fetch(`/projects/${this.projectId}/expenses`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                            body: JSON.stringify({
                                category:         this.draft.category,
                                amount:           this.draft.amount,
                                paid_at:          this.draft.paid_at,
                                paid_to:          this.draft.paid_to || null,
                                reference_number: this.draft.reference_number || null,
                                notes:            this.draft.notes || null,
                            }),
                        });
                        if (!res.ok) {
                            const body = await res.json().catch(() => ({}));
                            const detail = body.errors ? Object.values(body.errors).flat().join(' ') : (body.message || 'failed');
                            throw new Error(detail);
                        }
                        const fresh = await res.json();
                        this.rows.unshift({
                            id:               fresh.id,
                            category:         fresh.category,
                            amount:           Number(fresh.amount),
                            currency:         fresh.currency,
                            paid_at:          String(fresh.paid_at || '').slice(0, 10),
                            paid_to:          fresh.paid_to,
                            reference_number: fresh.reference_number,
                            notes:            fresh.notes,
                            created_by:       fresh.created_by?.name ?? null,
                            _saving:          false,
                        });
                        // Reset draft but preserve today's date for quick consecutive entries.
                        this.draft = { category: 'transport', amount: null, paid_at: new Date().toISOString().slice(0, 10), paid_to: '', reference_number: '', notes: '' };
                    } catch (e) { toast(e.message, 'error'); }
                },

                async remove(row) {
                    if (!await confirmAction({ title: 'Delete expense', message: `Delete this ${row.category} expense (${this.fmt(row.amount)} OMR)?`, confirmText: 'Delete' })) return;
                    try {
                        const res = await fetch(`/projects/${this.projectId}/expenses/${row.id}`, {
                            method: 'DELETE',
                            headers: { 'X-CSRF-TOKEN': this.csrf() },
                        });
                        if (!res.ok) throw new Error('failed');
                        this.rows = this.rows.filter(r => r.id !== row.id);
                    } catch (e) { toast(e.message, 'error'); }
                },
            };
        }
        </script>
    </section>
    @endif

    <script>
    function workflowPanel(initialRows, tsrs, employees, tsrEligibility, workflowId, lodAreaFactor) {
        return {
            rows: initialRows.map(r => ({ ...r, _saving: false })),
            tsrs, employees, tsrEligibility, workflowId,
            lodAreaFactor: Number(lodAreaFactor) || 1,
            // Default to the editable table, not the read-only diagram — that's
            // where the work happens. init() restores the user's last tab.
            view: 'list',

            // Persist the active tab across the full-page reloads that edits
            // trigger (rework spawn, P/Q/S recompute) so saving a cell doesn't
            // bounce the user back to a different tab. Per-workflow, per session.
            init() {
                const key = 'pd:view:' + this.workflowId;
                try {
                    const saved = sessionStorage.getItem(key);
                    if (saved) this.view = saved;
                    this.$watch('view', v => sessionStorage.setItem(key, v));
                } catch (e) { /* storage unavailable — keep default */ }
            },

            // Actual h = K × LOD × area × employee_factor. Method "Resp" is
            // a zero-time gate (handled in TaskScheduler), so the column
            // shows 0 for those.
            actualHours(row) {
                if (row.method === 'Resp') return 0;
                const ef = parseFloat(row.employee_hours_factor ?? 1) || 1;
                // ops/Resp are fixed operational work — project LOD/area don't
                // scale them (matches FactorCalculator::complexityMultiplier).
                const la = (row.method === 'ops' || row.method === 'Resp') ? 1 : this.lodAreaFactor;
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

            // S column (delay_working_days) is in *days*; rendered as % where
            // 1 working day = 100% — same convention as the master sheet.
            formatDelayDays(value) {
                if (value === null || value === undefined || isNaN(value)) return '—';
                const v    = Number(value);
                const sign = v > 0 ? '+' : '';
                return sign + Math.round(v * 100) + '%';
            },

            // T column ratio (delay_to_task_ratio) is a fraction of task length.
            formatPct(value) {
                if (value === null || value === undefined || isNaN(value)) return '—';
                const sign = value > 0 ? '+' : '';
                return sign + Math.round(value * 100) + '%';
            },

            // T = (R − Q) workday-hours ÷ K. Not persisted — recomputed live
            // from the refreshed Q + R after a save (mirrors the sheet).
            computeDelayToTask(row) {
                if (row.method === 'Client Meeting') return null;
                if (!row.manual_override_finish || !row.actual_expected_finish) return null;
                const hours = parseFloat(row.expected_hours ?? 0);
                if (!(hours > 0)) return null;
                const r = new Date(row.manual_override_finish.replace(' ', 'T'));
                const q = new Date(row.actual_expected_finish.replace(' ', 'T'));
                if (isNaN(r) || isNaN(q)) return null;
                const days = (r.getTime() - q.getTime()) / 86400000;
                // Match PHP round() (half away from zero) so the live value
                // equals the server's delayToTaskRatio after a save.
                const ratio = days * {{ (int) config('scheduling.workday_end_hour') - (int) config('scheduling.workday_start_hour') }} / hours;
                return Math.sign(ratio) * Math.round(Math.abs(ratio) * 10000) / 10000;
            },

            // ---- Tree helpers ------------------------------------------------
            // `rows` is strictly root tasks. Their subtasks live in
            // row.subtasks (the dedicated `subtasks` table).
            topLevel() {
                return [...this.rows].sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
            },

            // DAG layout — mirrors templates.blade.php so the project diagram
            // groups tasks by their longest-path distance from a root and
            // renders parallel branches side-by-side instead of as a single
            // vertical chain. Same shape as the template diagram so admins
            // see the same structure they wired up on /templates.
            layerOf(task, seen = new Set()) {
                if (!task) return 0;
                if (seen.has(task.id)) return 0;
                seen.add(task.id);
                const prereqs = task.prerequisites ?? [];
                if (prereqs.length === 0) return 0;
                let max = 0;
                for (const p of prereqs) {
                    const up = this.rows.find(t => t.id === p.id);
                    if (up) max = Math.max(max, this.layerOf(up, seen) + 1);
                }
                return max;
            },
            layeredTasks() {
                const grouped = {};
                for (const t of this.topLevel()) {
                    const L = this.layerOf(t);
                    (grouped[L] ||= []).push(t);
                }
                return Object.keys(grouped)
                    .map(k => parseInt(k, 10))
                    .sort((a, b) => a - b)
                    .map(k => grouped[k]);
            },
            // One-hop downstream — what opens when this task finishes. Used
            // for the "→ unlocks" badge below each card.
            dependentsOfTask(taskId) {
                return this.rows.filter(t =>
                    (t.prerequisites ?? []).some(p => p.id === taskId)
                );
            },
            subtasksOf(task) {
                return (task.subtasks ?? []).slice().sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
            },
            // Count of subtasks still in flight (locked / open / in_progress).
            // Used to gate "Mark phase done".
            pendingSubsOf(task) {
                return this.subtasksOf(task).filter(s => s.status !== 'done' && s.status !== 'skipped').length;
            },
            allSubtasks() {
                return this.rows.flatMap(r => this.subtasksOf(r));
            },
            jumpToParent: null, // set when navigating from Main tasks → Subtasks tab
            statusChip(status) {
                return {
                    locked:      'bg-slate-100 text-slate-500',
                    open:        'bg-sky-100 text-sky-700',
                    in_progress: 'bg-amber-100 text-amber-700',
                    done:        'bg-emerald-100 text-emerald-700',
                    skipped:     'bg-slate-100 text-slate-400',
                }[status] ?? 'bg-slate-100 text-slate-500';
            },
            empStatusChip(s) {
                return {
                    to_do:       'bg-slate-100 text-slate-600',
                    in_progress: 'bg-amber-100 text-amber-700',
                    done:        'bg-emerald-100 text-emerald-700',
                }[s] ?? 'bg-slate-100 text-slate-500';
            },
            phaseRing(phase) {
                return {
                    locked:      'border-slate-200',
                    open:        'border-sky-300 shadow-sky-100',
                    in_progress: 'border-amber-300 shadow-amber-100',
                    done:        'border-emerald-300 shadow-emerald-100',
                    skipped:     'border-slate-200 opacity-60',
                }[phase.status] ?? 'border-slate-200';
            },


            /**
             * Engineers eligible for a given TSR. If `keepAssignedId` is provided
             * and that user isn't in the eligibility list (e.g., they were assigned
             * before the list was tightened, or by a seeder), include them anyway
             * with a "(not eligible)" marker — otherwise the <select> wouldn't be
             * able to preselect the saved assignee and the row would falsely look
             * Unassigned on refresh.
             *
             * Empty eligibility list = no restriction → return all employees.
             */
            tsrMethod(tsrId) {
                if (!tsrId) return null;
                const t = this.tsrs.find(x => String(x.id) === String(tsrId));
                return t ? t.method : null;
            },
            // The roles that actually execute a task — the only people the
            // assignee picker should offer. Managers (admin/pm/bd) don't do the
            // work and shouldn't appear:
            //   · accounting / finance TSRs → the accountant
            //   · everything else          → engineers + freelancers
            executorPoolFor(tsrId) {
                const method = (this.tsrMethod(tsrId) || '').toLowerCase();
                return (method === 'accounting' || method === 'finance')
                    ? ['accountant']
                    : ['engineer', 'freelancer'];
            },
            eligibleFor(tsrId, keepAssignedId = null) {
                // An explicit TSR eligibility list (tsr_user) wins and is shown
                // verbatim — the admin deliberately picked those people. With no
                // explicit list, fall back to the method's executor pool (NOT
                // "everyone", which was the bug).
                const allowed = tsrId ? this.tsrEligibility[String(tsrId)] : null;
                let base;
                if (allowed && allowed.length) {
                    base = this.employees.filter(u => allowed.includes(String(u.id)));
                } else {
                    const pool = this.executorPoolFor(tsrId);
                    base = this.employees.filter(u => (u.roles || []).some(r => pool.includes(r)));
                }

                // Always keep the current assignee visible — even a legacy
                // out-of-pool one — so the <select> never hides who's on the task.
                if (keepAssignedId && !base.find(u => String(u.id) === String(keepAssignedId))) {
                    const current = this.employees.find(u => String(u.id) === String(keepAssignedId));
                    if (current) base = [{ ...current, name: current.name + ' (current)' }, ...base];
                }
                return base;
            },
            error: '',

            // Case-request modal state (engineer-only path). Targets a main task
            // OR a single subtask (when the phase has subtasks, requests are
            // per-subtask).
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
                this.reqOpen = false; this.reqTask = null; this.reqIsSubtask = false; this.reqError = '';
            },
            async submitRequest() {
                this.reqError = ''; this.reqBusy = true;
                try {
                    const url = this.reqIsSubtask
                        ? `/subtasks/${this.reqTask.id}/case-requests`
                        : `/tasks/${this.reqTask.id}/case-requests`;
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(this.reqDraft),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'failed'));
                    }
                    this.reqTask.pending_to_case = this.reqDraft.to_case;
                    this.reqTask.pending_reason  = this.reqDraft.reason;
                    this.closeRequest();
                } catch (e) {
                    this.reqError = e.message;
                } finally {
                    this.reqBusy = false;
                }
            },

            csrf() { return document.querySelector('meta[name=csrf-token]').content; },

            // Admin/PM pick edit/redesign on the case dropdown → spawn a rework
            // (a NEW task/subtask with the chosen case; the original is kept).
            // Normal = nothing to do.
            async applyCase(row, isSubtask) {
                const to = row.case;
                if (to !== 'edit' && to !== 'redesign') return;
                const url = isSubtask ? `/subtasks/${row.id}/rework` : `/tasks/${row.id}/rework`;
                try {
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ to_case: to }),
                    });
                    if (!res.ok) {
                        const b = await res.json().catch(() => ({}));
                        throw new Error(b.message || (b.errors ? Object.values(b.errors).flat().join(' ') : 'Rework failed'));
                    }
                    location.reload(); // the new rework row appears; original stays Normal
                } catch (e) {
                    toast(e.message, 'error');
                    location.reload(); // re-sync the dropdown to the persisted value
                }
            },

            async save(row, field) {
                row._saving = true;
                try {
                    const payload = {}; payload[field] = row[field] === '' ? null : row[field];
                    const res = await fetch(`/tasks/${row.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || (body.errors ? Object.values(body.errors).flat().join(' ') : 'save failed'));
                    }
                    const fresh = await fetch(`/tasks/${row.id}`, { headers: { 'Accept': 'application/json' }}).then(r => r.json());
                    Object.assign(row, {
                        assigned_to:            fresh.assigned_to !== null && fresh.assigned_to !== undefined ? String(fresh.assigned_to) : '',
                        tsr_id:                 fresh.tsr_id !== null && fresh.tsr_id !== undefined ? String(fresh.tsr_id) : '',
                        case:                   fresh.case,
                        status:                 fresh.status,
                        employee_status:        fresh.employee_status,
                        assigned_date:          fresh.assigned_date?.slice(0,10) ?? '',
                        expected_hours:         fresh.expected_hours === null || fresh.expected_hours === undefined ? null : Number(fresh.expected_hours),
                        employee_hours_factor:  Number(fresh.employee_hours_factor ?? 1) || 1,
                        client_expected_finish: fresh.client_expected_finish?.replace('T',' ').slice(0,16) ?? null,
                        actual_expected_finish: fresh.actual_expected_finish?.replace('T',' ').slice(0,16) ?? null,
                        delay_working_days:     fresh.delay_working_days,
                        manual_override_finish: fresh.manual_override_finish?.replace('T',' ').slice(0,16) ?? null,
                    });
                    // T (delay-to-task) isn't persisted — recompute locally from
                    // the refreshed Q + R, same as the sheet.
                    row.delay_to_task_ratio = this.computeDelayToTask(row);
                    // Case drives Actual h / KPI (server-computed factors) — reload
                    // so the row shows the recomputed values, not a stale factor.
                    if (field === 'case') location.reload();
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },
            async startTask(row) {
                await fetch(`/tasks/${row.id}/start`, { method: 'POST', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                location.reload();
            },
            async completeTask(row) {
                const res = await fetch(`/tasks/${row.id}/complete`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() }
                });
                if (!res.ok) {
                    const body = await res.json().catch(() => ({}));
                    toast(body.message || `Couldn't approve (HTTP ${res.status}).`, "error");
                    return;
                }
                location.reload();
            },
            async completeSubtask(row) {
                await fetch(`/subtasks/${row.id}/complete`, { method: 'POST', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                location.reload();
            },
            async saveSub(sub, field) {
                const previous = sub[field];
                try {
                    const payload = {}; payload[field] = sub[field] === '' ? null : sub[field];
                    const res = await fetch(`/subtasks/${sub.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        const detail = body.errors
                            ? Object.values(body.errors).flat().join(' ')
                            : (body.message || `HTTP ${res.status}`);
                        throw new Error(detail);
                    }
                    // These drive server-computed values (Actual h / KPI, or the
                    // P/Q/S chain) — reload so the row reflects them, not stale data.
                    // Marking the subtask done now auto-stamps R server-side, so
                    // reload too: S (delay-to-client) and T (delay-to-task) only
                    // appear once that fresh R is back from the server.
                    if (['case', 'assigned_to', 'assigned_date', 'manual_override_finish'].includes(field)
                        || (field === 'employee_status' && sub.employee_status === 'done')) {
                        location.reload();
                    }
                } catch (e) {
                    toast(e.message, "error");
                    // Reload so the dropdown re-syncs to the last persisted value.
                    location.reload();
                }
            },
        };
    }
    </script>
</x-layout>
