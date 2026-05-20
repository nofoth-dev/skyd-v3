<x-layout heading="Reports" subheading="Performance · delays · TSR overruns">

    {{-- ============ Portfolio totals ============
         Top row is the lifecycle breakdown — Locked + Open + In Progress +
         Done sums to Total (each task lives in exactly one of those states).
         "Overdue" sits in its own row because it overlaps the live buckets:
         a delayed task is still Open or In Progress, the overdue chip is
         just a health signal on top. --}}
    <section class="mb-6">
        @php
            $tone = [
                'slate'   => 'from-slate-100 to-white text-slate-700',
                'amber'   => 'from-amber-50 to-white text-amber-700',
                'indigo'  => 'from-indigo-50 to-white text-indigo-700',
                'violet'  => 'from-violet-50 to-white text-violet-700',
                'emerald' => 'from-emerald-50 to-white text-emerald-700',
                'rose'    => 'from-rose-50 to-white text-rose-700',
            ];
            $lifecycleCards = [
                ['label' => 'Total tasks',  'value' => $totals['total'],       'tone' => 'slate',   'hint' => 'every task in the system'],
                ['label' => 'Locked',       'value' => $totals['locked'],      'tone' => 'amber',   'hint' => 'waiting on a prereq'],
                ['label' => 'Open',         'value' => $totals['open'],        'tone' => 'indigo',  'hint' => 'ready, not started'],
                ['label' => 'In progress',  'value' => $totals['in_progress'], 'tone' => 'violet',  'hint' => 'actively being worked'],
                ['label' => 'Completed',    'value' => $totals['done'],        'tone' => 'emerald', 'hint' => 'finished + closed'],
            ];
        @endphp

        <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
            @foreach($lifecycleCards as $c)
                <div class="rounded-2xl bg-gradient-to-br {{ $tone[$c['tone']] }} ring-1 ring-slate-200 px-4 py-3 shadow-sm">
                    <div class="text-[11px] uppercase tracking-widest text-slate-500">{{ $c['label'] }}</div>
                    <div class="text-3xl font-semibold tabular-nums mt-1">{{ number_format($c['value']) }}</div>
                    <div class="text-[10px] text-slate-400 mt-0.5">{{ $c['hint'] }}</div>
                </div>
            @endforeach
        </div>

        <div class="grid grid-cols-1 md:grid-cols-5 gap-3 mt-3">
            <div class="md:col-span-5 rounded-2xl bg-gradient-to-br {{ $tone['rose'] }} ring-1 ring-rose-200 px-4 py-3 shadow-sm flex items-center justify-between">
                <div>
                    <div class="text-[11px] uppercase tracking-widest text-rose-500">Overdue (health signal)</div>
                    <div class="text-[10px] text-slate-500 mt-0.5">Counts any live or finished task with positive working-day delay. Overlaps the buckets above — not a separate state.</div>
                </div>
                <div class="text-3xl font-semibold tabular-nums">{{ number_format($totals['overdue']) }}</div>
            </div>
        </div>
    </section>

    {{-- ============ Employee performance ============ --}}
    <section class="mb-8">
        <header class="flex items-end justify-between mb-2">
            <div>
                <h3 class="text-base font-semibold tracking-tight">Employee performance</h3>
                <p class="text-xs text-slate-500">Ranked by total KPI earned. On-time rate is over finished tasks only.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">{{ count($employees) }} engineers</span>
        </header>

        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-x-auto">
            <table class="w-full text-sm min-w-[820px]">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-left">#</th>
                        <th class="px-3 py-2 text-left">Employee</th>
                        <th class="px-3 py-2 text-left">Role</th>
                        <th class="px-3 py-2 text-right">Tasks (done / total)</th>
                        <th class="px-3 py-2 text-right">Open</th>
                        <th class="px-3 py-2 text-right">Σ KPI</th>
                        <th class="px-3 py-2 text-right">Avg delay (wd)</th>
                        <th class="px-3 py-2 text-right">Max delay</th>
                        <th class="px-3 py-2 text-right">Late tasks</th>
                        <th class="px-3 py-2 text-right">On-time</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($employees as $i => $row)
                        <tr class="border-t border-slate-100 hover:bg-slate-50/60">
                            <td class="px-3 py-2 tabular-nums text-slate-400">{{ $i + 1 }}</td>
                            <td class="px-3 py-2 font-medium">{{ $row['name'] }}</td>
                            <td class="px-3 py-2">
                                <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide bg-slate-100 text-slate-700">
                                    {{ $row['role'] }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                <span class="text-emerald-700 font-medium">{{ $row['done'] }}</span>
                                <span class="text-slate-400"> / {{ $row['total'] }}</span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums text-indigo-700">{{ $row['open'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums font-semibold text-violet-700">{{ number_format($row['kpi_total'], 2) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums
                                {{ $row['avg_delay'] === null ? 'text-slate-400'
                                   : ($row['avg_delay'] > 0 ? 'text-rose-600'
                                      : ($row['avg_delay'] < 0 ? 'text-emerald-600' : 'text-slate-500')) }}">
                                @if($row['avg_delay'] === null)
                                    —
                                @else
                                    {{ ($row['avg_delay'] > 0 ? '+' : '') . number_format($row['avg_delay'], 2) }}
                                @endif
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums {{ $row['max_delay'] > 0 ? 'text-rose-600' : 'text-slate-400' }}">
                                {{ $row['max_delay'] > 0 ? number_format($row['max_delay'], 1) : '—' }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $row['late_count'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                @if($row['on_time_rate'] === null)
                                    <span class="text-slate-400">—</span>
                                @else
                                    @php
                                        $rate = (int) $row['on_time_rate'];
                                        $cls  = $rate >= 90 ? 'bg-emerald-100 text-emerald-700'
                                              : ($rate >= 70 ? 'bg-amber-100 text-amber-700'
                                              : 'bg-rose-100 text-rose-700');
                                    @endphp
                                    <span class="px-2 py-0.5 rounded-full text-[10px] {{ $cls }}">{{ $rate }}%</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="py-10 text-center text-slate-400">No assigned tasks yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    {{-- ============ Top delayed tasks ============ --}}
    <section class="mb-8">
        <header class="flex items-end justify-between mb-2">
            <div>
                <h3 class="text-base font-semibold tracking-tight">Most delayed tasks</h3>
                <p class="text-xs text-slate-500">Live tasks (or recently finished) whose engineer-actual finish beats the client-promised finish by the most working days.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">top {{ count($topDelays) }}</span>
        </header>

        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-x-auto">
            <table class="w-full text-sm min-w-[780px]">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-left">Task</th>
                        <th class="px-3 py-2 text-left">TSR</th>
                        <th class="px-3 py-2 text-left">Project</th>
                        <th class="px-3 py-2 text-left">Client</th>
                        <th class="px-3 py-2 text-left">Engineer</th>
                        <th class="px-3 py-2 text-left">Status</th>
                        <th class="px-3 py-2 text-right">Client h</th>
                        <th class="px-3 py-2 text-right">Delay (wd)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($topDelays as $row)
                        <tr class="border-t border-slate-100 hover:bg-slate-50/60">
                            <td class="px-3 py-2 font-medium">{{ $row['name'] }}</td>
                            <td class="px-3 py-2 text-slate-600">{{ $row['tsr'] ?? '—' }}</td>
                            <td class="px-3 py-2">
                                @if($row['project_id'])
                                    <a href="/projects-page/{{ $row['project_id'] }}" class="text-indigo-600 hover:underline">{{ $row['project'] }}</a>
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-slate-600">{{ $row['client'] ?? '—' }}</td>
                            <td class="px-3 py-2 text-slate-600">{{ $row['assignee'] ?? '—' }}</td>
                            <td class="px-3 py-2">
                                @php
                                    $statusCls = match ($row['status']) {
                                        'done'        => 'bg-emerald-100 text-emerald-700',
                                        'in_progress' => 'bg-indigo-100 text-indigo-700',
                                        default       => 'bg-slate-100 text-slate-600',
                                    };
                                @endphp
                                <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide {{ $statusCls }}">
                                    {{ str_replace('_', ' ', $row['status']) }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums text-slate-600">{{ $row['expected_h'] ?? '—' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums font-semibold text-rose-600">
                                +{{ number_format((float) $row['delay_days'], 1) }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-10 text-center text-slate-400">No delayed tasks. Everything's on schedule.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    {{-- ============ TSR overrun leaderboard ============ --}}
    <section class="mb-8">
        <header class="flex items-end justify-between mb-2">
            <div>
                <h3 class="text-base font-semibold tracking-tight">TSRs that consistently overrun</h3>
                <p class="text-xs text-slate-500">Average delay across every completed run of a TSR. Filtered to TSRs with at least 3 finished runs so the ranking is meaningful.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">top {{ count($tsrOverruns) }}</span>
        </header>

        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-x-auto">
            <table class="w-full text-sm min-w-[680px]">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-left">#</th>
                        <th class="px-3 py-2 text-left">TSR</th>
                        <th class="px-3 py-2 text-right">Baseline h</th>
                        <th class="px-3 py-2 text-right">Completed runs</th>
                        <th class="px-3 py-2 text-right">Late runs</th>
                        <th class="px-3 py-2 text-right">Late rate</th>
                        <th class="px-3 py-2 text-right">Avg delay (wd)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($tsrOverruns as $i => $row)
                        <tr class="border-t border-slate-100 hover:bg-slate-50/60">
                            <td class="px-3 py-2 tabular-nums text-slate-400">{{ $i + 1 }}</td>
                            <td class="px-3 py-2 font-medium">{{ $row['name'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums text-slate-600">{{ $row['baseline_hours'] ?? '—' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $row['completed'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $row['late_count'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                @php
                                    $r   = (int) $row['late_rate'];
                                    $cls = $r >= 60 ? 'bg-rose-100 text-rose-700'
                                         : ($r >= 30 ? 'bg-amber-100 text-amber-700'
                                         : 'bg-emerald-100 text-emerald-700');
                                @endphp
                                <span class="px-2 py-0.5 rounded-full text-[10px] {{ $cls }}">{{ $r }}%</span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums font-semibold {{ $row['avg_delay'] > 0 ? 'text-rose-600' : 'text-slate-500' }}">
                                {{ $row['avg_delay'] > 0 ? '+' . number_format($row['avg_delay'], 2) : '0' }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-400">Not enough completed runs to rank TSRs yet (need ≥ 3 finished tasks per TSR).</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

</x-layout>
