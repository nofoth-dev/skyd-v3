@php
    use App\Models\Payment;
    use App\Models\Project;
    use App\Models\WorkflowTask;

    $me = auth()->user();
    // Two-tier gate: $canView opens the page; $canManage gates every
    // mutation control (add row, edit cells, mark received, delete).
    // Admin/PM land here for oversight, accountant for actual work.
    $canView   = $me?->canViewPayments() ?? false;
    $canManage = $me?->canManagePayments() ?? false;
    abort_unless($canView, 403, 'Only admin, PM or accountant can view payments.');

    // Pull every "open + financial" workflow task once, keyed by project id,
    // so each project card can flag the instalments the accountant still
    // owes a record for. Same matcher as WorkflowTask::isFinancialTask() —
    // TSR name contains "payment" (case-insensitive) OR method = 'Finance'.
    $pendingByProject = WorkflowTask::with(['tsr:id,name,method', 'workflow:id,project_id'])
        ->where('status', 'open')
        ->whereHas('tsr', fn ($q) => $q
            ->where('method', 'Finance')
            ->orWhereRaw('LOWER(name) LIKE ?', ['%payment%']))
        ->get()
        ->groupBy(fn (WorkflowTask $t) => $t->workflow?->project_id);

    // Every project gets a row even with an empty ledger — accountant needs
    // to see projects-without-payments so they can start a ledger from here.
    $projects = Project::with(['client:id,name', 'payments.receivedBy:id,name'])
        ->orderBy('name')
        ->get()
        ->map(function (Project $p) use ($pendingByProject) {
            $totals  = $p->paymentTotals();
            $pending = $pendingByProject->get($p->id, collect());
            return [
                'id'             => $p->id,
                'name'           => $p->name,
                'client_name'    => $p->client?->name,
                'status'         => $p->status,
                'financial'      => $p->financialStatus(),
                'billed'         => $totals['billed'],
                'received'       => $totals['received'],
                'balance'        => $totals['billed'] - $totals['received'],
                'count'          => $totals['count'],
                'received_count' => $totals['received_count'],
                'payments'       => $p->payments->map(fn (Payment $row) => [
                    'id'                  => $row->id,
                    'label'               => $row->label,
                    'amount'              => (float) $row->amount,
                    'currency'            => $row->currency,
                    'due_date'            => $row->due_date?->format('Y-m-d'),
                    'received_at'         => $row->received_at?->format('Y-m-d'),
                    'received_by'         => $row->receivedBy?->name,
                    'notes'               => $row->notes,
                    'sort_order'          => $row->sort_order,
                ])->values(),
                // Open payment-tied tasks waiting to be recorded as instalments.
                'pending_tasks'  => $pending->map(fn (WorkflowTask $t) => [
                    'id'   => $t->id,
                    'name' => $t->name,
                ])->values(),
            ];
        });

    // Roll-up across the whole portfolio — the four header tiles.
    $billed    = $projects->sum('billed');
    $received  = $projects->sum('received');
    $balance   = $billed - $received;
    $pendingProjects = $projects->where('financial', 'pending')->count();
    $pendingTaskTotal = $projects->sum(fn ($p) => count($p['pending_tasks']));
@endphp

<x-layout heading="Payments" subheading="Accountant ledger · {{ $projects->count() }} projects · {{ number_format($balance, 2) }} OMR outstanding">

    <div x-data="paymentsPage({{ Js::from($projects) }}, {{ Js::from($canManage) }})" class="space-y-5">

        <x-page-hero
            eyebrow="Money in"
            title='Project <span class="text-gradient">payments</span>, one ledger.'
            subtitle="Mark each instalment received as it lands. When every row is collected, the project is financially complete."
            tone="emerald" />

        {{-- Portfolio totals --}}
        <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
            <div class="bg-white rounded-2xl border border-slate-200 px-4 py-3 shadow-sm">
                <div class="text-[10px] uppercase tracking-widest text-slate-500">Total billed</div>
                <div class="text-lg font-semibold tabular-nums mt-1">{{ number_format($billed, 2) }} <span class="text-xs text-slate-400">OMR</span></div>
            </div>
            <div class="bg-emerald-50 rounded-2xl border border-emerald-200 px-4 py-3 shadow-sm">
                <div class="text-[10px] uppercase tracking-widest text-emerald-700">Received</div>
                <div class="text-lg font-semibold tabular-nums mt-1 text-emerald-800">{{ number_format($received, 2) }} <span class="text-xs text-emerald-600">OMR</span></div>
            </div>
            <div class="bg-amber-50 rounded-2xl border border-amber-200 px-4 py-3 shadow-sm">
                <div class="text-[10px] uppercase tracking-widest text-amber-700">Outstanding</div>
                <div class="text-lg font-semibold tabular-nums mt-1 text-amber-800">{{ number_format($balance, 2) }} <span class="text-xs text-amber-600">OMR</span></div>
            </div>
            <div class="bg-teal-50 rounded-2xl border border-teal-200 px-4 py-3 shadow-sm"
                 :title="'{{ $pendingTaskTotal }} payment task(s) waiting'">
                <div class="text-[10px] uppercase tracking-widest text-teal-700">Tasks waiting</div>
                <div class="text-lg font-semibold tabular-nums mt-1 text-teal-800">{{ $pendingTaskTotal }}</div>
            </div>
        </div>

        {{-- Project list — each card expands inline to show its payment rows --}}
        <div class="space-y-3">
            <template x-for="project in projects" :key="project.id">
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                    {{-- Card header — totals + expand toggle --}}
                    <button @click="toggle(project.id)" type="button"
                            class="w-full text-left px-4 py-3 flex items-center gap-3 hover:bg-slate-50 transition">
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="font-semibold truncate" x-text="project.name"></span>
                                <template x-if="project.client_name">
                                    <span class="text-xs text-slate-400 truncate">· <span x-text="project.client_name"></span></span>
                                </template>
                            </div>
                            <div class="mt-1 flex items-center gap-2 text-[11px] tabular-nums text-slate-500">
                                <span x-text="`${project.received_count}/${project.count} received`"></span>
                                <span>·</span>
                                <span>billed <span x-text="fmt(project.billed)"></span></span>
                                <span>·</span>
                                <span>received <span class="text-emerald-700" x-text="fmt(project.received)"></span></span>
                                <span>·</span>
                                <span :class="project.balance > 0 ? 'text-amber-700 font-semibold' : 'text-emerald-700'">
                                    balance <span x-text="fmt(project.balance)"></span>
                                </span>
                            </div>
                        </div>

                        {{-- Payment-task-waiting badge — only when there are tasks the accountant hasn't recorded yet. --}}
                        <template x-if="(project.pending_tasks ?? []).length > 0">
                            <span class="text-[10px] uppercase tracking-widest px-2 py-1 rounded-full bg-teal-100 text-teal-700 inline-flex items-center gap-1"
                                  :title="'Open payment tasks waiting for an instalment: ' + project.pending_tasks.map(t => t.name).join(', ')">
                                <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 10-12 0v3.2c0 .5-.2 1-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                                <span x-text="project.pending_tasks.length"></span> waiting
                            </span>
                        </template>

                        {{-- Financial status badge --}}
                        <span class="text-[10px] uppercase tracking-widest px-2 py-1 rounded-full"
                              :class="{
                                  'bg-emerald-100 text-emerald-700': project.financial === 'paid',
                                  'bg-amber-100 text-amber-700':     project.financial === 'pending',
                                  'bg-slate-100 text-slate-500':     project.financial === 'none',
                              }"
                              x-text="project.financial"></span>

                        <svg class="h-4 w-4 text-slate-400 transition" :class="open[project.id] && 'rotate-180'"
                             fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
                        </svg>
                    </button>

                    {{-- Expanded body --}}
                    <div x-show="open[project.id]" x-cloak x-transition class="border-t border-slate-100">

                        {{-- Open payment-tied workflow tasks waiting to be
                             turned into an instalment row. One click on
                             "Record payment" pre-fills the add form below
                             with the task's name; the accountant just types
                             the amount + Add. --}}
                        <template x-if="(project.pending_tasks ?? []).length > 0">
                            <div class="px-3 py-2 bg-teal-50/40 border-b border-teal-100 space-y-1">
                                <div class="text-[10px] uppercase tracking-widest text-teal-700 mb-1">
                                    <span x-text="project.pending_tasks.length"></span> payment task<span x-show="project.pending_tasks.length !== 1">s</span> waiting for a record
                                </div>
                                <template x-for="t in project.pending_tasks" :key="t.id">
                                    <div class="flex items-center justify-between gap-2 text-xs bg-white border border-teal-200 rounded-lg px-3 py-2">
                                        <div class="flex items-center gap-2 min-w-0">
                                            <svg class="h-3.5 w-3.5 text-teal-600 shrink-0" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                            <span class="font-medium truncate" x-text="t.name"></span>
                                        </div>
                                        <button x-show="canManage" @click="prefillFromTask(project, t)"
                                                class="text-[11px] font-medium text-white bg-teal-600 hover:bg-teal-700 rounded px-2.5 py-1 shrink-0">
                                            Record payment →
                                        </button>
                                        <span x-show="!canManage" class="text-[10px] uppercase tracking-widest text-slate-400 shrink-0">awaiting accountant</span>
                                    </div>
                                </template>
                            </div>
                        </template>

                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="px-3 py-2 text-left">Instalment</th>
                                    <th class="px-3 py-2 text-right">Amount</th>
                                    <th class="px-3 py-2 text-left">Due</th>
                                    <th class="px-3 py-2 text-left">Received</th>
                                    <th class="px-3 py-2 text-left">By</th>
                                    <th class="px-3 py-2 w-32"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="row in project.payments" :key="row.id">
                                    <tr class="border-t border-slate-100" :class="row._saving && 'opacity-60'">
                                        <td class="px-3 py-1.5">
                                            <input x-model="row.label" @change="save(project, row, 'label')" :disabled="!canManage"
                                                   class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full font-medium focus:bg-white focus:ring-1 focus:ring-emerald-400 focus:outline-none disabled:cursor-default disabled:text-slate-700">
                                        </td>
                                        <td class="px-3 py-1.5 text-right">
                                            <input type="number" step="0.01" min="0"
                                                   x-model.number="row.amount" @change="save(project, row, 'amount')" :disabled="!canManage"
                                                   class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-28 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-emerald-400 focus:outline-none disabled:cursor-default disabled:text-slate-700">
                                            <span class="text-[10px] text-slate-400 ml-1" x-text="row.currency"></span>
                                        </td>
                                        <td class="px-3 py-1.5">
                                            <input type="date" x-model="row.due_date" @change="save(project, row, 'due_date')" :disabled="!canManage"
                                                   class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded text-xs focus:bg-white focus:ring-1 focus:ring-emerald-400 focus:outline-none disabled:cursor-default">
                                        </td>
                                        <td class="px-3 py-1.5">
                                            <input type="date" x-model="row.received_at" @change="save(project, row, 'received_at')" :disabled="!canManage"
                                                   :class="row.received_at ? 'text-emerald-700 font-medium' : 'text-slate-400'"
                                                   class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded text-xs focus:bg-white focus:ring-1 focus:ring-emerald-400 focus:outline-none disabled:cursor-default">
                                        </td>
                                        <td class="px-3 py-1.5 text-xs text-slate-500" x-text="row.received_by ?? '—'"></td>
                                        <td class="px-3 py-1.5 text-right">
                                            {{-- Write controls hide entirely for admin/PM — they see the ledger but can't move money figures. --}}
                                            <template x-if="canManage && !row.received_at">
                                                <button @click="markReceived(project, row)"
                                                        class="text-[11px] font-medium text-emerald-700 hover:bg-emerald-50 px-2 py-1 rounded"
                                                        title="Stamp received_at = today and audit you as the receiver">
                                                    mark received
                                                </button>
                                            </template>
                                            <button x-show="canManage" @click="remove(project, row)"
                                                    class="text-slate-400 hover:text-rose-600 ml-1" title="Delete">
                                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                            </button>
                                        </td>
                                    </tr>
                                </template>
                                <tr x-show="project.payments.length === 0">
                                    <td colspan="6" class="py-6 text-center text-slate-400 text-xs">
                                        <span x-show="canManage">No instalments yet — add the first one below.</span>
                                        <span x-show="!canManage">No instalments yet — the accountant hasn't recorded anything for this project.</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        {{-- Add instalment row — accountant only. --}}
                        <div x-show="canManage"
                             class="border-t border-slate-100 bg-slate-50/40 px-3 py-2 flex flex-wrap items-center gap-2"
                             :data-project-draft="project.id">
                            <input x-model="drafts[project.id].label" placeholder="e.g. 2nd Payment"
                                   class="text-sm border-slate-300 rounded-lg px-2 py-1 flex-1 min-w-[140px]">
                            <input type="number" step="0.01" min="0" x-model.number="drafts[project.id].amount" placeholder="Amount"
                                   class="text-sm border-slate-300 rounded-lg px-2 py-1 w-28 text-right tabular-nums">
                            <input type="date" x-model="drafts[project.id].due_date"
                                   class="text-sm border-slate-300 rounded-lg px-2 py-1 text-xs">
                            <button @click="add(project)"
                                    :disabled="!drafts[project.id].label || drafts[project.id].amount == null"
                                    class="text-xs font-medium text-white bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 rounded-lg px-3 py-1.5">
                                + Add instalment
                            </button>
                        </div>
                    </div>
                </div>
            </template>

            <div x-show="projects.length === 0" class="text-center py-16 text-slate-400">
                No projects yet — create one in <a href="{{ route('projects.page') }}" class="text-emerald-600 hover:underline">Projects</a> first.
            </div>
        </div>
    </div>

    <script>
    function paymentsPage(initial, canManage) {
        return {
            projects: initial.map(p => ({ ...p, payments: p.payments.map(r => ({ ...r, _saving: false })) })),
            // Mirrors $me->canManagePayments() on the server — accountant only.
            // Admin/PM render the same page but every mutation control hides
            // behind this flag and every fetch is short-circuited so we don't
            // ship optimistic UI for actions the API will reject.
            canManage: !!canManage,
            open: {},
            drafts: {},

            init() {
                // Pre-seed a blank add-form draft per project so the v-model
                // bindings inside the expanded body always have something to
                // bind to (Alpine objects need pre-declared keys to be reactive).
                // Auto-expand projects that have payment tasks waiting — the
                // accountant lands on the page and immediately sees what
                // needs recording, no manual clicking through every card.
                this.projects.forEach(p => {
                    this.drafts[p.id] = { label: '', amount: null, due_date: null, task_id: null };
                    this.open[p.id] = (p.pending_tasks ?? []).length > 0;
                });
            },

            csrf() { return document.querySelector('meta[name=csrf-token]').content; },
            toggle(id) { this.open[id] = !this.open[id]; },

            // "Record payment" button on a pending task: drop the task name
            // into the add-instalment form below so the accountant only has
            // to type the amount. We don't auto-amount because the workflow
            // task has no money figure — it's a follow-up, not a quote.
            prefillFromTask(project, task) {
                this.drafts[project.id].label   = task.name;
                this.drafts[project.id].amount  = null;
                // Remember which workflow task we're closing so add() can
                // mark it done after the instalment lands.
                this.drafts[project.id].task_id = task.id;
                this.open[project.id] = true;
                this.$nextTick(() => {
                    const el = document.querySelector(`[data-project-draft="${project.id}"] input[type="number"]`);
                    el?.focus();
                });
            },
            fmt(n) { return Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
            // Server returns received_at / due_date as ISO 8601 ("…T00:00:00.000000Z");
            // <input type="date"> only renders the leading YYYY-MM-DD, so without
            // this slice the value silently blanks out after a save round-trip
            // (the bug that made "change Received and the date doesn't update").
            dateOnly(v) { return v ? String(v).slice(0, 10) : null; },

            // Re-roll the project-card totals from its current payment rows
            // — keeps the header in sync with inline edits without a re-fetch.
            recalc(project) {
                project.billed         = project.payments.reduce((s, r) => s + Number(r.amount || 0), 0);
                project.received       = project.payments.filter(r => !!r.received_at).reduce((s, r) => s + Number(r.amount || 0), 0);
                project.balance        = project.billed - project.received;
                project.count          = project.payments.length;
                project.received_count = project.payments.filter(r => !!r.received_at).length;
                project.financial      = project.count === 0
                    ? 'none'
                    : (project.received_count === project.count ? 'paid' : 'pending');
            },

            async add(project) {
                const d = this.drafts[project.id];
                try {
                    const res = await fetch('/payments', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ project_id: project.id, label: d.label, amount: d.amount, due_date: d.due_date || null }),
                    });
                    if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'failed');
                    const fresh = await res.json();
                    project.payments.push({
                        id: fresh.id,
                        label: fresh.label,
                        amount: Number(fresh.amount),
                        currency: fresh.currency,
                        due_date: this.dateOnly(fresh.due_date),
                        received_at: this.dateOnly(fresh.received_at),
                        received_by: fresh.received_by?.name ?? null,
                        notes: fresh.notes,
                        sort_order: fresh.sort_order,
                        _saving: false,
                    });

                    // Close the loop on the engineer side only: mark the
                    // task's employee_status='done' (the accountant's part
                    // is done — they recorded the instalment). Workflow
                    // status stays whatever it was; admin/PM still has to
                    // hit "Mark phase done" to advance the DAG. This mirrors
                    // how engineers flag their work without auto-cascading.
                    if (d.task_id) {
                        try {
                            await fetch(`/tasks/${d.task_id}`, {
                                method: 'PATCH',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                                body: JSON.stringify({ employee_status: 'done' }),
                            });
                            project.pending_tasks = (project.pending_tasks || []).filter(t => t.id !== d.task_id);
                        } catch (_) { /* best-effort */ }
                    }

                    this.drafts[project.id] = { label: '', amount: null, due_date: null, task_id: null };
                    this.recalc(project);
                } catch (e) { toast(e.message, "error"); }
            },

            async save(project, row, field) {
                row._saving = true;
                try {
                    let value = row[field];
                    if (value === '') value = null;
                    const res = await fetch(`/payments/${row.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ [field]: value }),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        const detail = body.errors ? Object.values(body.errors).flat().join(' ') : (body.message || `HTTP ${res.status}`);
                        throw new Error(`Save failed: ${detail}`);
                    }
                    const fresh = await res.json();
                    // received_by may have been auto-stamped server-side — refresh it.
                    // dateOnly() converts the ISO datetime back to YYYY-MM-DD so
                    // the <input type="date"> keeps showing the value (otherwise
                    // it blanks out and the user thinks the save didn't stick).
                    row.received_at = this.dateOnly(fresh.received_at);
                    row.due_date    = this.dateOnly(fresh.due_date);
                    row.received_by = fresh.received_by?.name ?? null;
                    this.recalc(project);
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },

            async markReceived(project, row) {
                row._saving = true;
                try {
                    const res = await fetch(`/payments/${row.id}/mark-received`, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                    });
                    if (!res.ok) throw new Error('failed');
                    const fresh = await res.json();
                    row.received_at = this.dateOnly(fresh.received_at);
                    row.received_by = fresh.received_by?.name ?? null;
                    this.recalc(project);
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },

            async remove(project, row) {
                if (!confirm(`Delete instalment "${row.label}"?`)) return;
                const res = await fetch(`/payments/${row.id}`, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                if (res.ok) {
                    project.payments = project.payments.filter(r => r.id !== row.id);
                    this.recalc(project);
                }
            },
        };
    }
    </script>
</x-layout>
