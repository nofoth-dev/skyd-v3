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
            ->whereIn('method', ['Finance', 'accounting'])
            ->orWhereRaw('LOWER(name) LIKE ?', ['%payment%']))
        ->get()
        ->groupBy(fn (WorkflowTask $t) => $t->workflow?->project_id);

    // Every project gets a row even with an empty ledger — accountant needs
    // to see projects-without-payments so they can start a ledger from here.
    $projects = Project::with([
            'client:id,name',
            'payments.receivedBy:id,name',
            'payments.adjustments.createdBy:id,name',
        ])
        ->orderBy('name')
        ->get()
        ->map(function (Project $p) use ($pendingByProject) {
            $totals  = $p->paymentTotals();
            $pending = $pendingByProject->get($p->id, collect());
            $overdue = $p->payments->filter(fn ($r) => $r->isOverdue())->count();
            return [
                'id'              => $p->id,
                'name'            => $p->name,
                'client_name'     => $p->client?->name,
                'status'          => $p->status,
                'contract_value'  => $p->contract_value !== null ? (float) $p->contract_value : null,
                'currency'        => $p->currency ?? 'OMR',
                'financial'       => $p->financialStatus(),
                'billed'          => $totals['billed'],
                'received'        => $totals['received'],
                'balance'         => $totals['outstanding'],
                'count'           => $totals['count'],
                'received_count'  => $totals['received_count'],
                'overdue_count'   => $overdue,
                'payments'        => $p->payments->map(function (Payment $row) {
                    $vat = $row->vatBreakdown();
                    return [
                        'id'                  => $row->id,
                        'label'               => $row->label,
                        'amount'              => (float) $row->amount,
                        'received_amount'     => $row->received_amount !== null ? (float) $row->received_amount : null,
                        'effective_received'  => $row->effectiveReceivedAmount(),
                        'currency'            => $row->currency,
                        'payment_method'      => $row->payment_method,
                        'reference_number'    => $row->reference_number,
                        'receipt_number'      => $row->receipt_number,
                        'vat_rate'            => (float) ($row->vat_rate ?? 0),
                        'vat_amount'          => $vat['vat'],
                        'net_amount'          => $vat['net'],
                        'due_date'            => $row->due_date?->format('Y-m-d'),
                        'received_at'         => $row->received_at?->format('Y-m-d'),
                        'received_by'         => $row->receivedBy?->name,
                        'notes'               => $row->notes,
                        'sort_order'          => $row->sort_order,
                        'is_overdue'          => $row->isOverdue(),
                        'days_overdue'        => $row->daysOverdue(),
                        'is_frozen'           => $row->received_at !== null,
                        'adjustments'         => $row->adjustments->map(fn ($a) => [
                            'id'         => $a->id,
                            'type'       => $a->type,
                            'amount'     => (float) $a->amount,
                            'reason'     => $a->reason,
                            'created_by' => $a->createdBy?->name,
                            'created_at' => $a->created_at?->format('Y-m-d'),
                        ])->values(),
                    ];
                })->values(),
                // Open payment-tied tasks waiting to be recorded as instalments.
                'pending_tasks'  => $pending->map(fn (WorkflowTask $t) => [
                    'id'   => $t->id,
                    'name' => $t->name,
                ])->values(),
            ];
        });

    // Roll-up across the whole portfolio — header tiles.
    $billed    = $projects->sum('billed');
    $received  = $projects->sum('received');
    $balance   = $billed - $received;
    $pendingProjects = $projects->whereIn('financial', ['pending', 'partial'])->count();
    $overdueTotal    = $projects->sum('overdue_count');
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
        <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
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
            {{-- Phase 2 — Overdue is its own tile, links to /payments-page/aging
                 for the buckets breakdown. Red when there's anything overdue
                 so the accountant's eye snaps to it. --}}
            <a href="{{ route('payments.aging') }}"
               class="rounded-2xl border px-4 py-3 shadow-sm transition hover:scale-[1.02]
                      {{ $overdueTotal > 0 ? 'bg-rose-50 border-rose-200' : 'bg-slate-50 border-slate-200' }}">
                <div class="text-[10px] uppercase tracking-widest {{ $overdueTotal > 0 ? 'text-rose-700' : 'text-slate-500' }}">Overdue</div>
                <div class="text-lg font-semibold tabular-nums mt-1 {{ $overdueTotal > 0 ? 'text-rose-800' : 'text-slate-700' }}">{{ $overdueTotal }}</div>
                <div class="text-[10px] {{ $overdueTotal > 0 ? 'text-rose-600' : 'text-slate-400' }} mt-0.5">View aging →</div>
            </a>
            <div class="bg-teal-50 rounded-2xl border border-teal-200 px-4 py-3 shadow-sm"
                 :title="'{{ $pendingTaskTotal }} payment task(s) waiting'">
                <div class="text-[10px] uppercase tracking-widest text-teal-700">Tasks waiting</div>
                <div class="text-lg font-semibold tabular-nums mt-1 text-teal-800">{{ $pendingTaskTotal }}</div>
            </div>
        </div>

        {{-- Adjustment modal (Phase 4). Opened from the "+ add" on any
             frozen payment row's adjustments panel. Refund / discount /
             write_off + reason; PaymentTotals folds these into running
             billed/received automatically. --}}
        <div x-show="adjOpen" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div @click.outside="closeAdjustment()"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 scale-95"
                 x-transition:enter-end="opacity-100 scale-100"
                 class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold">File an adjustment</h3>
                        <p class="text-xs text-slate-500" x-text="adjTarget?.label"></p>
                    </div>
                    <button @click="closeAdjustment()" class="text-slate-400 hover:text-slate-700 p-1">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                <div class="p-5 space-y-4 text-sm">
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1.5">Type <span class="text-rose-500">*</span></label>
                        <div class="grid grid-cols-3 gap-2">
                            <button type="button" @click="adjDraft.type = 'refund'"
                                    :class="adjDraft.type === 'refund' ? 'border-rose-400 bg-rose-50' : 'border-slate-200 hover:border-slate-300'"
                                    class="p-2.5 rounded-xl border-2 text-left transition">
                                <div class="font-medium text-xs">refund</div>
                                <div class="text-[10px] text-slate-500 mt-0.5">money sent back</div>
                            </button>
                            <button type="button" @click="adjDraft.type = 'discount'"
                                    :class="adjDraft.type === 'discount' ? 'border-amber-400 bg-amber-50' : 'border-slate-200 hover:border-slate-300'"
                                    class="p-2.5 rounded-xl border-2 text-left transition">
                                <div class="font-medium text-xs">discount</div>
                                <div class="text-[10px] text-slate-500 mt-0.5">post-receipt reduction</div>
                            </button>
                            <button type="button" @click="adjDraft.type = 'write_off'"
                                    :class="adjDraft.type === 'write_off' ? 'border-slate-400 bg-slate-50' : 'border-slate-200 hover:border-slate-300'"
                                    class="p-2.5 rounded-xl border-2 text-left transition">
                                <div class="font-medium text-xs">write-off</div>
                                <div class="text-[10px] text-slate-500 mt-0.5">forgiven balance</div>
                            </button>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1.5">Amount <span class="text-rose-500">*</span></label>
                        <input type="number" step="0.01" min="0.01" x-model.number="adjDraft.amount"
                               class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition tabular-nums">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1.5">Reason <span class="text-rose-500">*</span></label>
                        <textarea x-model="adjDraft.reason" rows="3" minlength="5"
                                  placeholder="Why this adjustment? (visible in audit log)"
                                  class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition"></textarea>
                    </div>
                    <div x-show="adjError" x-text="adjError" class="text-xs text-rose-600 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2"></div>
                </div>
                <div class="px-5 py-3 border-t border-slate-100 bg-slate-50/50 flex justify-end gap-2">
                    <button @click="closeAdjustment()" class="text-sm text-slate-600 hover:text-slate-900 px-3 py-1.5">Cancel</button>
                    <button @click="submitAdjustment()"
                            :disabled="!adjDraft.type || !adjDraft.amount || !adjDraft.reason || adjDraft.reason.length < 5 || adjBusy"
                            class="text-sm font-semibold text-white bg-gradient-to-r from-indigo-500 to-violet-500 disabled:opacity-50 hover:scale-[1.02] disabled:hover:scale-100 rounded-xl px-4 py-1.5 shadow transition">
                        <span x-show="!adjBusy">File adjustment</span>
                        <span x-show="adjBusy" x-cloak>Saving…</span>
                    </button>
                </div>
            </div>
        </div>

        {{-- Project list — each card expands inline to show its payment rows --}}
        <div class="space-y-3">
            <template x-for="project in projects" :key="project.id">
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                    {{-- ============ Card header (collapsed view) ============
                         Big project title + client subtitle on top, then a 3-column
                         stat strip (Billed / Received / Balance) with a progress
                         bar so the accountant scans "where is each project
                         financially?" without parsing a run-on subtitle line. --}}
                    <button @click="toggle(project.id)" type="button"
                            class="w-full text-left px-5 pt-4 pb-3 flex flex-col gap-3 hover:bg-slate-50/60 transition">
                        <div class="flex items-start gap-3">
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <h3 class="text-base font-semibold truncate" x-text="project.name"></h3>

                                    {{-- Financial-status pill — bigger + dot for at-a-glance scan. --}}
                                    <span class="text-[10px] uppercase tracking-widest px-2 py-0.5 rounded-full inline-flex items-center gap-1.5"
                                          :class="{
                                              'bg-emerald-100 text-emerald-700': project.financial === 'paid',
                                              'bg-amber-100 text-amber-700':     project.financial === 'partial',
                                              'bg-rose-100 text-rose-700':       project.financial === 'pending',
                                              'bg-slate-100 text-slate-500':     project.financial === 'none',
                                          }">
                                        <span class="h-1.5 w-1.5 rounded-full"
                                              :class="{
                                                  'bg-emerald-500': project.financial === 'paid',
                                                  'bg-amber-500':   project.financial === 'partial',
                                                  'bg-rose-500':    project.financial === 'pending',
                                                  'bg-slate-400':   project.financial === 'none',
                                              }"></span>
                                        <span x-text="project.financial"></span>
                                    </span>

                                    {{-- Payment-task-waiting badge — appears only when work is queued for the accountant. --}}
                                    <template x-if="(project.pending_tasks ?? []).length > 0">
                                        <span class="text-[10px] uppercase tracking-widest px-2 py-0.5 rounded-full bg-teal-100 text-teal-700 inline-flex items-center gap-1"
                                              :title="'Open payment tasks waiting for an instalment: ' + project.pending_tasks.map(t => t.name).join(', ')">
                                            <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 10-12 0v3.2c0 .5-.2 1-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                                            <span x-text="project.pending_tasks.length"></span> waiting
                                        </span>
                                    </template>
                                </div>
                                <p class="text-xs text-slate-500 truncate mt-0.5">
                                    <template x-if="project.client_name">
                                        <span x-text="project.client_name"></span>
                                    </template>
                                    <template x-if="!project.client_name">
                                        <span class="italic">No client</span>
                                    </template>
                                    <span class="text-slate-300 mx-1">·</span>
                                    <span x-text="`${project.received_count} of ${project.count} instalment${project.count === 1 ? '' : 's'} received`"></span>
                                </p>
                            </div>

                            <svg class="h-4 w-4 text-slate-400 transition mt-1" :class="open[project.id] && 'rotate-180'"
                                 fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
                            </svg>
                        </div>

                        {{-- Contract-value band — the agreed total and how much
                             is left to collect against it. Independent of the
                             Billed/Received/Balance strip (which tracks invoicing
                             progress); this one tracks contract progress. The
                             "Remaining" figure is contract_value − received and
                             updates live via recalc() the moment any instalment
                             is marked received or an adjustment lands. --}}
                        <template x-if="project.contract_value">
                            <div class="rounded-xl border border-indigo-100 bg-gradient-to-r from-indigo-50/70 to-violet-50/40 px-3.5 py-2.5">
                                <div class="flex items-center justify-between gap-3 flex-wrap">
                                    <div class="flex items-center gap-2 text-xs min-w-0">
                                        <svg class="h-3.5 w-3.5 text-indigo-600 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                        <span class="text-[10px] uppercase tracking-widest text-indigo-700">Contract</span>
                                        <span class="font-semibold tabular-nums text-indigo-900">
                                            <span x-text="fmt(project.contract_value)"></span>
                                            <span class="text-[10px] text-indigo-600 ml-0.5" x-text="project.currency || 'OMR'"></span>
                                        </span>
                                    </div>
                                    <div class="text-[11px] tabular-nums flex items-center gap-3 flex-wrap">
                                        <span>
                                            <span class="text-indigo-600/70">Received</span>
                                            <span class="font-semibold ml-1 text-emerald-700"><span x-text="fmt(project.received)"></span></span>
                                        </span>
                                        <span class="text-indigo-200">·</span>
                                        <span>
                                            <span class="text-indigo-600/70">Remaining</span>
                                            <span class="font-semibold ml-1"
                                                  :class="(project.contract_value - project.received) > 0.005 ? 'text-indigo-900' : 'text-emerald-700'">
                                                <span x-text="fmt(Math.max(0, project.contract_value - project.received))"></span>
                                            </span>
                                        </span>
                                        {{-- Over-collected warning — received > contract. Rare
                                             but possible (over-payment, currency drift, double
                                             receipt). Surfaces so the accountant doesn't miss it. --}}
                                        <template x-if="(project.received - project.contract_value) > 0.005">
                                            <span class="text-[10px] uppercase tracking-wide px-1.5 py-0.5 rounded bg-rose-100 text-rose-700"
                                                  :title="'Received exceeds contract by ' + fmt(project.received - project.contract_value) + ' ' + (project.currency || 'OMR')">
                                                over +<span class="tabular-nums" x-text="fmt(project.received - project.contract_value)"></span>
                                            </span>
                                        </template>
                                    </div>
                                </div>
                                <div class="mt-2 h-1.5 bg-indigo-100/70 rounded-full overflow-hidden">
                                    <div class="h-full bg-gradient-to-r from-indigo-500 to-violet-500 transition-all duration-500"
                                         :style="`width: ${Math.min(100, Math.round((project.received / Math.max(project.contract_value, 1)) * 100))}%`"></div>
                                </div>
                                <div class="text-[10px] text-indigo-600/80 tabular-nums mt-1 text-right">
                                    <span x-text="Math.min(100, Math.round((project.received / Math.max(project.contract_value, 1)) * 100))"></span>% collected against contract
                                </div>
                            </div>
                        </template>

                        {{-- Stat strip — three columns aligned tabular for at-a-glance comparison.
                             Tracks invoicing progress (Billed = Σ instalment amounts) which is
                             separate from contract progress above (Contract = signed total). --}}
                        <div class="grid grid-cols-3 gap-3 text-xs">
                            <div class="bg-slate-50 rounded-lg px-3 py-2">
                                <div class="text-[10px] uppercase tracking-widest text-slate-500">Billed</div>
                                <div class="text-sm font-semibold tabular-nums mt-0.5"><span x-text="fmt(project.billed)"></span> <span class="text-[10px] text-slate-400">OMR</span></div>
                            </div>
                            <div class="bg-emerald-50 rounded-lg px-3 py-2">
                                <div class="text-[10px] uppercase tracking-widest text-emerald-700">Received</div>
                                <div class="text-sm font-semibold tabular-nums mt-0.5 text-emerald-800"><span x-text="fmt(project.received)"></span> <span class="text-[10px] text-emerald-600">OMR</span></div>
                            </div>
                            <div class="rounded-lg px-3 py-2"
                                 :class="project.balance > 0 ? 'bg-amber-50' : 'bg-slate-50'">
                                <div class="text-[10px] uppercase tracking-widest"
                                     :class="project.balance > 0 ? 'text-amber-700' : 'text-slate-500'">Balance</div>
                                <div class="text-sm font-semibold tabular-nums mt-0.5"
                                     :class="project.balance > 0 ? 'text-amber-800' : 'text-slate-700'">
                                    <span x-text="fmt(project.balance)"></span> <span class="text-[10px] opacity-70">OMR</span>
                                </div>
                            </div>
                        </div>

                        {{-- Progress bar — received as fraction of billed. Hides when nothing billed. --}}
                        <template x-if="project.billed > 0">
                            <div>
                                <div class="h-1.5 bg-slate-100 rounded-full overflow-hidden">
                                    <div class="h-full transition-all duration-500"
                                         :class="project.financial === 'paid' ? 'bg-emerald-500' : 'bg-amber-400'"
                                         :style="`width: ${Math.min(100, Math.round((project.received / project.billed) * 100))}%`"></div>
                                </div>
                                <div class="text-[10px] text-slate-400 tabular-nums mt-1 text-right"
                                     x-text="Math.min(100, Math.round((project.received / project.billed) * 100)) + '% collected'"></div>
                            </div>
                        </template>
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

                        {{-- ============ Instalment list (card-style) ============
                             Replaced the dense 8-column table with one card per
                             instalment. Each card has: status bar on the left,
                             header (label + status pill), 2-col body (Billed /
                             Received), footer (due date · receiver · actions),
                             and a collapsible detail panel. --}}
                        <div class="px-4 py-3 space-y-2.5">
                            <template x-if="project.payments.length === 0">
                                <div class="text-center py-10 bg-slate-50 border border-dashed border-slate-200 rounded-2xl">
                                    <div class="text-sm font-medium text-slate-600">No instalments yet.</div>
                                    <div class="text-xs text-slate-400 mt-1">
                                        <span x-show="canManage">Add the first one below.</span>
                                        <span x-show="!canManage">The accountant hasn't recorded anything for this project.</span>
                                    </div>
                                </div>
                            </template>

                            <template x-for="row in project.payments" :key="row.id">
                                <div class="rounded-2xl border overflow-hidden transition"
                                     :class="[
                                         row._saving ? 'opacity-60' : '',
                                         row.is_frozen
                                             ? 'border-emerald-200 bg-emerald-50/30'
                                             : (row.is_overdue ? 'border-rose-200 bg-rose-50/30' : 'border-slate-200 bg-white'),
                                     ]">

                                    {{-- ============ Card header row ============ --}}
                                    <div class="flex items-stretch">
                                        {{-- Left status stripe — visual cue without using an icon column. --}}
                                        <div class="w-1.5 shrink-0"
                                             :class="row.is_frozen ? 'bg-emerald-500' : (row.is_overdue ? 'bg-rose-500' : 'bg-amber-400')"></div>

                                        <div class="flex-1 p-3.5 min-w-0">
                                            <div class="flex items-start gap-3 flex-wrap">
                                                {{-- Label + status pill --}}
                                                <div class="flex-1 min-w-0">
                                                    <div class="flex items-center gap-2 flex-wrap">
                                                        <input x-model="row.label" @change="save(project, row, 'label')"
                                                               :disabled="!canManage || row.is_frozen"
                                                               :title="row.is_frozen ? 'Received instalment — file an adjustment to change it.' : ''"
                                                               class="bg-transparent border-0 px-1.5 py-0.5 -mx-1.5 rounded font-semibold text-sm focus:bg-white focus:ring-1 focus:ring-emerald-400 focus:outline-none disabled:cursor-default disabled:text-slate-800">
                                                        <template x-if="row.is_frozen">
                                                            <span class="inline-flex items-center gap-1 text-[10px] uppercase tracking-wide px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700">
                                                                <svg class="h-2.5 w-2.5" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                                                received
                                                            </span>
                                                        </template>
                                                        <template x-if="!row.is_frozen && row.is_overdue">
                                                            <span class="inline-flex items-center gap-1 text-[10px] uppercase tracking-wide px-2 py-0.5 rounded-full bg-rose-100 text-rose-700"
                                                                  :title="row.days_overdue + ' days past due'">
                                                                overdue +<span class="tabular-nums" x-text="row.days_overdue"></span>
                                                            </span>
                                                        </template>
                                                        <template x-if="!row.is_frozen && !row.is_overdue">
                                                            <span class="text-[10px] uppercase tracking-wide text-amber-700 bg-amber-50 border border-amber-100 px-2 py-0.5 rounded-full">awaiting payment</span>
                                                        </template>
                                                    </div>

                                                    {{-- Footer line — due date · received_by --}}
                                                    <div class="mt-1.5 flex items-center gap-3 text-[11px] text-slate-500 flex-wrap">
                                                        <span class="inline-flex items-center gap-1" title="Due date">
                                                            <svg class="h-3 w-3 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                                            <input type="date" x-model="row.due_date" @change="save(project, row, 'due_date')"
                                                                   :disabled="!canManage || row.is_frozen"
                                                                   class="bg-transparent border-0 px-1 py-0 -mx-1 rounded text-[11px] focus:bg-white focus:ring-1 focus:ring-emerald-400 focus:outline-none disabled:cursor-default">
                                                        </span>
                                                        <template x-if="row.received_by">
                                                            <span class="inline-flex items-center gap-1" title="Recorded by">
                                                                <svg class="h-3 w-3 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16 11a4 4 0 10-8 0 4 4 0 008 0zM4 21a8 8 0 0116 0"/></svg>
                                                                <span x-text="row.received_by"></span>
                                                            </span>
                                                        </template>
                                                        <template x-if="row.received_at">
                                                            <span class="text-emerald-700">received <span x-text="row.received_at"></span></span>
                                                        </template>
                                                    </div>
                                                </div>

                                                {{-- Money block — billed (always) + received (when paid) --}}
                                                <div class="flex items-start gap-4 shrink-0 tabular-nums">
                                                    <div class="text-right">
                                                        <div class="text-[10px] uppercase tracking-widest text-slate-500">Billed</div>
                                                        <div class="text-sm font-semibold">
                                                            <input type="number" step="0.01" min="0"
                                                                   x-model.number="row.amount" @change="save(project, row, 'amount')"
                                                                   :disabled="!canManage || row.is_frozen"
                                                                   :title="row.is_frozen ? 'Received — file an adjustment instead.' : ''"
                                                                   class="bg-transparent border-0 px-1 py-0 -mx-1 rounded w-24 text-right focus:bg-white focus:ring-1 focus:ring-emerald-400 focus:outline-none disabled:cursor-default disabled:text-slate-900">
                                                            <span class="text-[10px] text-slate-400 ml-0.5" x-text="row.currency"></span>
                                                        </div>
                                                    </div>
                                                    <div class="text-right">
                                                        <div class="text-[10px] uppercase tracking-widest"
                                                             :class="row.received_at ? (row.effective_received < row.amount ? 'text-amber-700' : 'text-emerald-700') : 'text-slate-400'">Received</div>
                                                        <div class="text-sm font-semibold"
                                                             :class="row.received_at ? (row.effective_received < row.amount ? 'text-amber-700' : 'text-emerald-700') : 'text-slate-300'">
                                                            <template x-if="!row.received_at">—</template>
                                                            <template x-if="row.received_at">
                                                                <span>
                                                                    <span x-text="fmt(row.effective_received)"></span>
                                                                    <template x-if="row.effective_received < row.amount">
                                                                        <span class="text-[9px] uppercase tracking-wide ml-1 px-1 py-0.5 rounded bg-amber-100 text-amber-700">partial</span>
                                                                    </template>
                                                                </span>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </div>

                                                {{-- Actions --}}
                                                <div class="flex items-center gap-1 shrink-0">
                                                    <template x-if="canManage && !row.received_at">
                                                        <button @click="markReceived(project, row)"
                                                                class="text-[11px] font-medium text-white bg-emerald-500 hover:bg-emerald-600 px-3 py-1.5 rounded-lg shadow-sm transition"
                                                                title="Stamp received_at = today, mark received_amount = amount, audit you as receiver">
                                                            Mark received
                                                        </button>
                                                    </template>
                                                    <button x-show="canManage && !row.is_frozen" @click="remove(project, row)"
                                                            class="text-slate-400 hover:text-rose-600 p-1.5 rounded-lg hover:bg-rose-50 transition"
                                                            title="Delete (only allowed before receipt)">
                                                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                                    </button>
                                                    <button @click="expandedRows[row.id] = !expandedRows[row.id]"
                                                            type="button"
                                                            :title="expandedRows[row.id] ? 'Hide details' : 'Show details (VAT / method / adjustments / history)'"
                                                            class="text-slate-400 hover:text-slate-700 p-1.5 rounded-lg hover:bg-slate-100 transition">
                                                        <svg class="h-4 w-4 transition" :class="expandedRows[row.id] && 'rotate-180'"
                                                             fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    {{-- ============ Detail panel (lazy-rendered when expanded) ============
                                         Three labelled sections side-by-side at desktop, stacked at
                                         mobile: Payment details / VAT / Adjustments. Plus an audit
                                         history pane underneath. --}}
                                    <div x-show="expandedRows[row.id]" x-cloak x-transition class="border-t border-slate-200 bg-white/60 px-5 py-5">
                                        <div class="grid grid-cols-1 md:grid-cols-3 gap-5">

                                            {{-- ─── Payment details ─── --}}
                                            <section class="space-y-3">
                                                <div class="flex items-center gap-2">
                                                    <div class="h-7 w-7 rounded-lg bg-indigo-100 text-indigo-700 flex items-center justify-center">
                                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M7 15h2m4 0h2M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                                    </div>
                                                    <h4 class="text-xs font-semibold text-slate-700 uppercase tracking-wider">Payment details</h4>
                                                </div>
                                                <div class="space-y-2.5">
                                                    <div>
                                                        <label class="block text-[10px] font-medium text-slate-500 uppercase tracking-wide mb-1">Method</label>
                                                        <select x-model="row.payment_method" @change="save(project, row, 'payment_method')"
                                                                :disabled="!canManage || row.is_frozen"
                                                                class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 disabled:bg-slate-50 disabled:text-slate-500 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                                            <option value="">— select —</option>
                                                            <option value="cash">cash</option>
                                                            <option value="bank">bank transfer</option>
                                                            <option value="cheque">cheque</option>
                                                            <option value="card">card</option>
                                                            <option value="other">other</option>
                                                        </select>
                                                    </div>
                                                    <div>
                                                        <label class="block text-[10px] font-medium text-slate-500 uppercase tracking-wide mb-1">Reference number</label>
                                                        <input x-model="row.reference_number" @change="save(project, row, 'reference_number')"
                                                               :disabled="!canManage || row.is_frozen"
                                                               placeholder="wire ref / cheque #"
                                                               class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 disabled:bg-slate-50 disabled:text-slate-500 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                                    </div>
                                                    <div>
                                                        <label class="block text-[10px] font-medium text-slate-500 uppercase tracking-wide mb-1">Receipt number</label>
                                                        <input x-model="row.receipt_number" @change="save(project, row, 'receipt_number')"
                                                               :disabled="!canManage || row.is_frozen"
                                                               placeholder="issued to client"
                                                               class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 disabled:bg-slate-50 disabled:text-slate-500 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                                    </div>
                                                    <template x-if="row.is_frozen">
                                                        <div>
                                                            <label class="block text-[10px] font-medium text-slate-500 uppercase tracking-wide mb-1">Received amount (frozen)</label>
                                                            <div class="flex items-center gap-2">
                                                                <input type="number" step="0.01" min="0"
                                                                       x-model.number="row.received_amount" disabled
                                                                       class="text-xs border-slate-200 rounded-lg px-2.5 py-1.5 w-32 bg-slate-50 text-slate-700 tabular-nums"
                                                                       :title="'Use an adjustment row to change.'">
                                                                <span class="text-[10px] text-slate-400" x-text="row.currency"></span>
                                                            </div>
                                                            <p class="text-[10px] text-slate-400 mt-1">File a refund / discount / write-off adjustment to change this.</p>
                                                        </div>
                                                    </template>
                                                </div>
                                            </section>

                                            {{-- ─── VAT split ─── --}}
                                            <section class="space-y-3">
                                                <div class="flex items-center gap-2">
                                                    <div class="h-7 w-7 rounded-lg bg-amber-100 text-amber-700 flex items-center justify-center">
                                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 7h6m-6 4h6m-6 4h6M5 4h14a1 1 0 011 1v14a1 1 0 01-1 1H5a1 1 0 01-1-1V5a1 1 0 011-1z"/></svg>
                                                    </div>
                                                    <h4 class="text-xs font-semibold text-slate-700 uppercase tracking-wider">VAT split</h4>
                                                </div>
                                                <div class="space-y-2.5">
                                                    <div>
                                                        <label class="block text-[10px] font-medium text-slate-500 uppercase tracking-wide mb-1">VAT rate (%)</label>
                                                        <div class="flex items-center gap-2">
                                                            <input type="number" step="0.01" min="0" max="100"
                                                                   x-model.number="row.vat_rate" @change="save(project, row, 'vat_rate')"
                                                                   :disabled="!canManage || row.is_frozen"
                                                                   class="text-xs border-slate-300 rounded-lg px-2.5 py-1.5 w-24 tabular-nums disabled:bg-slate-50 disabled:text-slate-500 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                                            <span class="text-[10px] text-slate-400">% (Oman 5%)</span>
                                                        </div>
                                                    </div>
                                                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-3 text-xs tabular-nums space-y-1.5">
                                                        <div class="flex justify-between">
                                                            <span class="text-slate-500">Gross (billed)</span>
                                                            <span class="font-medium text-slate-800" x-text="fmt(row.amount) + ' ' + row.currency"></span>
                                                        </div>
                                                        <div class="flex justify-between">
                                                            <span class="text-slate-500">VAT</span>
                                                            <span class="text-amber-700" x-text="fmt(vatOf(row)) + ' ' + row.currency"></span>
                                                        </div>
                                                        <div class="flex justify-between pt-1.5 border-t border-slate-200">
                                                            <span class="text-slate-500">Net</span>
                                                            <span class="font-semibold text-emerald-700" x-text="fmt(netOf(row)) + ' ' + row.currency"></span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </section>

                                            {{-- ─── Adjustments ─── --}}
                                            <section class="space-y-3">
                                                <div class="flex items-center justify-between gap-2">
                                                    <div class="flex items-center gap-2">
                                                        <div class="h-7 w-7 rounded-lg bg-violet-100 text-violet-700 flex items-center justify-center">
                                                            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                                                        </div>
                                                        <h4 class="text-xs font-semibold text-slate-700 uppercase tracking-wider">Adjustments</h4>
                                                    </div>
                                                    <button x-show="canManage && row.is_frozen"
                                                            @click="openAdjustment(row)"
                                                            class="text-[10px] font-semibold text-violet-700 hover:bg-violet-50 px-2 py-1 rounded transition">+ Add</button>
                                                </div>
                                                <template x-if="(row.adjustments ?? []).length === 0">
                                                    <div class="text-xs text-slate-400 italic bg-slate-50 border border-dashed border-slate-200 rounded-lg px-3 py-3 text-center">No adjustments filed.</div>
                                                </template>
                                                <div class="space-y-1.5">
                                                    <template x-for="a in row.adjustments" :key="a.id">
                                                        <div class="flex items-center gap-2 text-xs bg-white border border-slate-200 rounded-lg px-2.5 py-2">
                                                            <span :class="{
                                                                      'bg-rose-100 text-rose-700':    a.type === 'refund',
                                                                      'bg-amber-100 text-amber-700':  a.type === 'discount',
                                                                      'bg-slate-100 text-slate-700':  a.type === 'write_off',
                                                                  }"
                                                                  class="text-[9px] uppercase font-semibold px-1.5 py-0.5 rounded shrink-0" x-text="a.type"></span>
                                                            <span class="tabular-nums font-semibold shrink-0" x-text="fmt(a.amount)"></span>
                                                            <span class="text-slate-500 truncate flex-1" :title="a.reason" x-text="a.reason"></span>
                                                            <button x-show="canManage" @click="removeAdjustment(project, row, a)"
                                                                    class="text-slate-400 hover:text-rose-600 shrink-0" title="Delete adjustment">
                                                                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                                            </button>
                                                        </div>
                                                    </template>
                                                </div>
                                            </section>
                                        </div>

                                        {{-- Phase 3 — audit-log history pane. Lazy-loads on first
                                             expand (avoid a query per row on every render). Reads
                                             activity_logs entries scoped to this Payment id. --}}
                                        <div class="mt-5 pt-4 border-t border-slate-200" x-init="loadHistory(row, false)">
                                            <div class="flex items-center justify-between mb-3">
                                                <div class="flex items-center gap-2">
                                                    <div class="h-7 w-7 rounded-lg bg-slate-100 text-slate-700 flex items-center justify-center">
                                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 2m6-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                    </div>
                                                    <h4 class="text-xs font-semibold text-slate-700 uppercase tracking-wider">Audit history</h4>
                                                </div>
                                                <button @click="loadHistory(row, true)" type="button"
                                                        class="text-[10px] font-medium text-indigo-700 hover:bg-indigo-50 px-2 py-1 rounded transition"
                                                        title="Refresh from server">
                                                    refresh
                                                </button>
                                            </div>
                                            <div class="text-xs">
                                                <template x-if="row._historyLoading">
                                                    <div class="text-slate-400 italic text-center py-3">Loading…</div>
                                                </template>
                                                <template x-if="!row._historyLoading && (row._history ?? []).length === 0">
                                                    <div class="text-slate-400 italic text-center py-3 bg-slate-50 border border-dashed border-slate-200 rounded-lg">No history yet.</div>
                                                </template>
                                                <ol class="space-y-1.5">
                                                    <template x-for="h in (row._history ?? [])" :key="h.id">
                                                        <li class="flex items-start gap-2 bg-white border border-slate-200 rounded-lg px-3 py-2">
                                                            <span class="text-[9px] uppercase font-semibold px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-700 shrink-0 mt-0.5" x-text="h.action"></span>
                                                            <div class="flex-1 min-w-0">
                                                                <div class="text-slate-700 text-xs">
                                                                    <span class="font-medium" x-text="h.actor ?? 'system'"></span>
                                                                    <span class="text-slate-400 mx-1">·</span>
                                                                    <span class="text-slate-500 tabular-nums" x-text="(h.created_at || '').slice(0, 16).replace('T', ' ')"></span>
                                                                </div>
                                                                <template x-if="h.changes">
                                                                    <div class="text-[10px] text-slate-500 mt-1 font-mono break-all">
                                                                        <template x-for="(diff, field) in h.changes" :key="field">
                                                                            <div>
                                                                                <span class="text-slate-700" x-text="field"></span>:
                                                                                <span class="text-rose-600" x-text="JSON.stringify(diff.old)"></span>
                                                                                →
                                                                                <span class="text-emerald-700" x-text="JSON.stringify(diff.new)"></span>
                                                                            </div>
                                                                        </template>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </li>
                                                    </template>
                                                </ol>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>

                        {{-- Add instalment row — accountant only.
                             Labels are visible above each input (replaced the
                             placeholder-only layout — accountants couldn't tell
                             what a field was for once they started typing). --}}
                        <div x-show="canManage"
                             class="border-t border-slate-200 bg-slate-50/60 px-4 py-4"
                             :data-project-draft="project.id">
                            <div class="text-[10px] uppercase tracking-widest text-slate-500 font-semibold mb-3">
                                Add new instalment
                            </div>

                            {{-- Row 1 — required fields (label + amount) and the two most-common optionals (VAT + due date). --}}
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-600 mb-1">
                                        Instalment name <span class="text-rose-500">*</span>
                                    </label>
                                    <input x-model="drafts[project.id].label" placeholder="e.g. 2nd Payment"
                                           class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                    <p class="text-[10px] text-slate-400 mt-1">Short label shown in the ledger.</p>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-600 mb-1">
                                        Amount (gross, OMR) <span class="text-rose-500">*</span>
                                    </label>
                                    <input type="number" step="0.01" min="0" x-model.number="drafts[project.id].amount" placeholder="0.00"
                                           class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 text-right tabular-nums focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                    <p class="text-[10px] text-slate-400 mt-1">Total billed to the client, VAT-inclusive.</p>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-600 mb-1">VAT rate (%)</label>
                                    <input type="number" step="0.01" min="0" max="100" x-model.number="drafts[project.id].vat_rate" placeholder="5"
                                           class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 text-right tabular-nums focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                    <p class="text-[10px] text-slate-400 mt-1">Oman standard 5%. Set 0 if exempt.</p>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-600 mb-1">Due date</label>
                                    <input type="date" x-model="drafts[project.id].due_date"
                                           class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                    <p class="text-[10px] text-slate-400 mt-1">When the client is expected to pay.</p>
                                </div>
                            </div>

                            {{-- Row 2 — payment-method metadata. Optional, but
                                 fill it in at receipt time so reconciliation
                                 with the bank statement works later. --}}
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mt-3">
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-600 mb-1">Payment method</label>
                                    <select x-model="drafts[project.id].payment_method"
                                            class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                        <option value="">— select —</option>
                                        <option value="cash">cash</option>
                                        <option value="bank">bank transfer</option>
                                        <option value="cheque">cheque</option>
                                        <option value="card">card</option>
                                        <option value="other">other</option>
                                    </select>
                                    <p class="text-[10px] text-slate-400 mt-1">How the client will pay / paid.</p>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-600 mb-1">Reference number</label>
                                    <input x-model="drafts[project.id].reference_number" placeholder="wire ref / cheque #"
                                           class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                    <p class="text-[10px] text-slate-400 mt-1">Bank reference or cheque number.</p>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-600 mb-1">Receipt number</label>
                                    <input x-model="drafts[project.id].receipt_number" placeholder="REC-2026-…"
                                           class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                                    <p class="text-[10px] text-slate-400 mt-1">Receipt number issued to the client.</p>
                                </div>
                                <div class="flex items-end">
                                    <button @click="add(project)"
                                            :disabled="!drafts[project.id].label || drafts[project.id].amount == null"
                                            class="w-full text-xs font-semibold text-white bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 disabled:hover:bg-emerald-500 rounded-lg px-3 py-2 shadow-sm transition">
                                        + Add instalment
                                    </button>
                                </div>
                            </div>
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
            // Per-payment row expansion (the detail row with VAT / method /
            // adjustments). Keyed by payment.id for stable rendering.
            expandedRows: {},

            // Adjustment modal state (Phase 4).
            adjOpen: false,
            adjTarget: null,
            adjProjectRef: null,
            adjDraft: { type: '', amount: null, reason: '' },
            adjBusy: false,
            adjError: '',

            init() {
                // Pre-seed a blank add-form draft per project so the v-model
                // bindings inside the expanded body always have something to
                // bind to (Alpine objects need pre-declared keys to be reactive).
                // Auto-expand projects that have payment tasks waiting — the
                // accountant lands on the page and immediately sees what
                // needs recording, no manual clicking through every card.
                this.projects.forEach(p => {
                    this.drafts[p.id] = {
                        label: '', amount: null, due_date: null, task_id: null,
                        // Phase 6 / Phase 1: new fields exposed in the add form.
                        vat_rate: 5, payment_method: '', reference_number: '', receipt_number: '',
                    };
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

            // VAT helpers — treat amount as VAT-inclusive (matches the
            // server's Payment::vatBreakdown). Quick local math so the
            // detail row updates as the accountant types.
            vatOf(row) {
                const amt  = Number(row.amount || 0);
                const rate = Number(row.vat_rate || 0);
                if (rate <= 0) return 0;
                // Mirror Payment::vatBreakdown EXACTLY: round NET first, VAT is
                // the residual (rounding VAT first drifts by 0.01 at non-5% rates).
                const net = Math.round((amt / (1 + rate / 100)) * 100) / 100;
                return Math.round((amt - net) * 100) / 100;
            },
            netOf(row) {
                const amt  = Number(row.amount || 0);
                const rate = Number(row.vat_rate || 0);
                if (rate <= 0) return amt;
                return Math.round((amt / (1 + rate / 100)) * 100) / 100;
            },

            // Re-roll the project-card totals from its current payment rows
            // — keeps the header in sync with inline edits without a re-fetch.
            // Honours partial received_amount + adjustments (refund subtracts
            // from received, discount/write_off subtract from billed) so the
            // header numbers mirror Project::paymentTotals.
            recalc(project) {
                let billed = 0, received = 0, receivedCount = 0;
                for (const r of project.payments) {
                    billed   += Number(r.amount || 0);
                    if (r.received_at) {
                        receivedCount++;
                        received += (r.received_amount != null && r.received_amount !== '')
                            ? Number(r.received_amount)
                            : Number(r.amount || 0);
                    }
                    for (const a of (r.adjustments ?? [])) {
                        if (a.type === 'refund')                                  received -= Number(a.amount || 0);
                        if (a.type === 'discount' || a.type === 'write_off')      billed   -= Number(a.amount || 0);
                    }
                }
                project.billed         = Math.round(billed   * 100) / 100;
                project.received       = Math.round(received * 100) / 100;
                project.balance        = Math.round((billed - received) * 100) / 100;
                project.count          = project.payments.length;
                project.received_count = receivedCount;
                // Mirror Project::financialStatus exactly: compare ROUNDED totals
                // (float accumulators can land a hair below billed and flip the
                // badge on refresh), and treat a ledger netted to ≤0 by
                // discounts/write-offs (with money collected) as 'paid'.
                project.financial      = project.count === 0
                    ? 'none'
                    : (project.balance <= 0 && (project.received > 0 || project.billed > 0))
                        ? 'paid'
                        : (project.received > 0 ? 'partial' : 'pending');
            },

            // ----- Adjustment modal (Phase 4) -----
            openAdjustment(row) {
                // Find the parent project so submitAdjustment can splice
                // the new row + re-recalc its totals.
                this.adjTarget    = row;
                this.adjProjectRef = this.projects.find(p => (p.payments || []).some(x => x.id === row.id));
                this.adjDraft     = { type: '', amount: null, reason: '' };
                this.adjError     = '';
                this.adjOpen      = true;
            },
            closeAdjustment() {
                this.adjOpen = false;
                this.adjTarget = null;
                this.adjProjectRef = null;
                this.adjError = '';
            },
            async submitAdjustment() {
                this.adjBusy = true; this.adjError = '';
                try {
                    const res = await fetch(`/payments/${this.adjTarget.id}/adjustments`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(this.adjDraft),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || 'failed');
                    }
                    const fresh = await res.json();
                    this.adjTarget.adjustments = [...(this.adjTarget.adjustments ?? []), {
                        id: fresh.id,
                        type: fresh.type,
                        amount: Number(fresh.amount),
                        reason: fresh.reason,
                        created_by: fresh.created_by?.name ?? null,
                        created_at: this.dateOnly(fresh.created_at),
                    }];
                    if (this.adjProjectRef) this.recalc(this.adjProjectRef);
                    this.closeAdjustment();
                } catch (e) { this.adjError = e.message; }
                finally { this.adjBusy = false; }
            },
            async removeAdjustment(project, row, adj) {
                if (!await confirmAction({ title: 'Delete adjustment', message: `Delete this ${adj.type} adjustment? This rebalances the project totals.`, confirmText: 'Delete' })) return;
                try {
                    const res = await fetch(`/payment-adjustments/${adj.id}`, {
                        method: 'DELETE',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                    });
                    if (!res.ok) throw new Error('failed');
                    row.adjustments = (row.adjustments || []).filter(a => a.id !== adj.id);
                    this.recalc(project);
                } catch (e) { toast(e.message, 'error'); }
            },

            async add(project) {
                const d = this.drafts[project.id];
                try {
                    const res = await fetch('/payments', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({
                            project_id:       project.id,
                            label:            d.label,
                            amount:           d.amount,
                            due_date:         d.due_date || null,
                            vat_rate:         d.vat_rate ?? 5,
                            payment_method:   d.payment_method || null,
                            reference_number: d.reference_number || null,
                            receipt_number:   d.receipt_number || null,
                        }),
                    });
                    if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'failed');
                    const fresh = await res.json();
                    const amt  = Number(fresh.amount || 0);
                    const rate = Number(fresh.vat_rate || 0);
                    // Round NET first (match Payment::vatBreakdown), VAT residual.
                    const net  = rate > 0 ? Math.round((amt / (1 + rate / 100)) * 100) / 100 : amt;
                    project.payments.push({
                        id:               fresh.id,
                        label:            fresh.label,
                        amount:           amt,
                        received_amount:  fresh.received_amount != null ? Number(fresh.received_amount) : null,
                        effective_received: fresh.received_at ? amt : 0,
                        currency:         fresh.currency,
                        payment_method:   fresh.payment_method,
                        reference_number: fresh.reference_number,
                        receipt_number:   fresh.receipt_number,
                        vat_rate:         rate,
                        vat_amount:       Math.round((amt - net) * 100) / 100,
                        net_amount:       net,
                        due_date:         this.dateOnly(fresh.due_date),
                        received_at:      this.dateOnly(fresh.received_at),
                        received_by:      fresh.received_by?.name ?? null,
                        notes:            fresh.notes,
                        sort_order:       fresh.sort_order,
                        is_overdue:       false,
                        days_overdue:     null,
                        is_frozen:        false,
                        adjustments:      [],
                        _saving:          false,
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

                    this.drafts[project.id] = {
                        label: '', amount: null, due_date: null, task_id: null,
                        vat_rate: 5, payment_method: '', reference_number: '', receipt_number: '',
                    };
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
                    row.received_at      = this.dateOnly(fresh.received_at);
                    row.due_date         = this.dateOnly(fresh.due_date);
                    row.received_by      = fresh.received_by?.name ?? null;
                    // Pull the Phase 1/6 fields back so the detail panel
                    // doesn't drift after a server-side normalisation.
                    if (fresh.payment_method   !== undefined) row.payment_method   = fresh.payment_method;
                    if (fresh.reference_number !== undefined) row.reference_number = fresh.reference_number;
                    if (fresh.receipt_number   !== undefined) row.receipt_number   = fresh.receipt_number;
                    if (fresh.received_amount  !== undefined) row.received_amount  = fresh.received_amount != null ? Number(fresh.received_amount) : null;
                    if (fresh.vat_rate         !== undefined) row.vat_rate         = Number(fresh.vat_rate);
                    if (fresh.amount           !== undefined) row.amount           = Number(fresh.amount);
                    row.is_frozen = row.received_at !== null;
                    row.effective_received = row.received_at
                        ? (row.received_amount != null ? Number(row.received_amount) : Number(row.amount))
                        : 0;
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
                    row.received_at     = this.dateOnly(fresh.received_at);
                    row.received_by     = fresh.received_by?.name ?? null;
                    row.received_amount = fresh.received_amount != null ? Number(fresh.received_amount) : null;
                    row.is_frozen       = true;
                    row.effective_received = row.received_amount != null ? Number(row.received_amount) : Number(row.amount);
                    this.recalc(project);
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },

            async remove(project, row) {
                if (!await confirmAction({ title: 'Delete instalment', message: `Delete instalment "${row.label}"?`, confirmText: 'Delete' })) return;
                const res = await fetch(`/payments/${row.id}`, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                if (res.ok) {
                    project.payments = project.payments.filter(r => r.id !== row.id);
                    this.recalc(project);
                }
            },

            // Phase 3 — lazy-load the activity-log timeline for this payment.
            // First call hydrates row._history; later calls are no-ops unless
            // `force=true` (refresh button). We mutate `row` directly so
            // Alpine reacts without us having to splice the parent array.
            async loadHistory(row, force) {
                if (row._history && !force) return;
                row._historyLoading = true;
                try {
                    const res = await fetch(`/payments/${row.id}/history`, {
                        headers: { 'Accept': 'application/json' },
                    });
                    if (!res.ok) throw new Error('history fetch failed');
                    row._history = await res.json();
                } catch (e) {
                    row._history = [];
                } finally {
                    row._historyLoading = false;
                }
            },
        };
    }
    </script>
</x-layout>
