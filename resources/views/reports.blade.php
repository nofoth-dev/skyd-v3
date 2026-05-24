@php
    // Helpers used across the page so the template stays terse.
    $fmt = fn ($n, $d = 0) => number_format((float) $n, $d);
    $signed = fn ($n, $d = 1) => ($n > 0 ? '+' : '') . number_format((float) $n, $d);
    $delayClass = fn ($d) => $d === null
        ? 'text-slate-400'
        : ((float) $d > 0 ? 'text-rose-600' : ((float) $d < 0 ? 'text-emerald-600' : 'text-slate-500'));
    $statusBadge = [
        'open'        => 'bg-indigo-100 text-indigo-700',
        'in_progress' => 'bg-violet-100 text-violet-700',
        'done'        => 'bg-emerald-100 text-emerald-700',
        'locked'      => 'bg-amber-100 text-amber-700',
        'skipped'     => 'bg-slate-100 text-slate-500',
        'issues'      => 'bg-rose-100 text-rose-700',
        'hold'        => 'bg-amber-100 text-amber-700',
        'declined'    => 'bg-slate-200 text-slate-600',
    ];
    $priorityBadge = [
        'critical' => 'bg-rose-100 text-rose-700',
        'priority' => 'bg-amber-100 text-amber-700',
        'standard' => 'bg-slate-100 text-slate-500',
    ];

    // Period preset chips. Selected = $periodKey.
    $presets = [
        '7d'  => 'Last 7d',
        '30d' => 'Last 30d',
        '90d' => 'Last 90d',
        'qtr' => 'This quarter',
        'ytd' => 'YTD',
        'all' => 'All time',
    ];
@endphp

<x-layout heading="Reports" subheading="Performance · delays · throughput · client portfolio">

    {{-- ============ Filter bar ============ --}}
    <section class="mb-6">
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm px-4 sm:px-5 py-3 flex flex-wrap items-center gap-3">
            <div class="flex items-center gap-1.5">
                <svg class="h-4 w-4 text-indigo-500" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                <span class="text-[11px] uppercase tracking-widest text-slate-500">Period</span>
            </div>
            <div class="flex flex-wrap gap-1.5">
                @foreach($presets as $key => $label)
                    @php $active = $periodKey === $key; @endphp
                    <a href="?period={{ $key }}"
                       class="px-3 py-1.5 rounded-xl text-xs font-medium ring-1 transition
                              {{ $active
                                    ? 'bg-indigo-600 text-white ring-indigo-600 shadow-sm'
                                    : 'bg-slate-50 text-slate-700 ring-slate-200 hover:bg-slate-100' }}">
                        {{ $label }}
                    </a>
                @endforeach
            </div>

            <form method="GET" action="{{ route('reports.page') }}" class="ml-auto flex items-center gap-2">
                <span class="text-[11px] uppercase tracking-widest text-slate-500 hidden sm:inline">Custom</span>
                <input type="date" name="from" value="{{ $range['from']->format('Y-m-d') }}"
                       class="text-xs rounded-lg border border-slate-200 px-2 py-1.5 focus:border-indigo-400 focus:ring-1 focus:ring-indigo-200">
                <span class="text-slate-400 text-xs">→</span>
                <input type="date" name="to" value="{{ $range['to']->format('Y-m-d') }}"
                       class="text-xs rounded-lg border border-slate-200 px-2 py-1.5 focus:border-indigo-400 focus:ring-1 focus:ring-indigo-200">
                <button class="px-3 py-1.5 rounded-xl bg-slate-900 text-white text-xs font-semibold hover:bg-slate-800 transition">Apply</button>
            </form>
        </div>
        <p class="text-[11px] text-slate-400 mt-1.5 px-1">Showing <span class="font-medium text-slate-600">{{ $periodLabel }}</span> · {{ $range['from']->format('d M Y') }} → {{ $range['to']->format('d M Y') }}. KPI cards compare against the immediately preceding window of the same length.</p>
    </section>

    {{-- ============ Hero KPI strip with deltas ============ --}}
    @php
        $deltaPill = function ($v, $unit = '%', $invert = false) {
            if ($v === null) {
                return ['—', 'bg-slate-100 text-slate-500'];
            }
            $up = $v > 0;
            $good = $invert ? !$up : $up;
            $cls = ($v == 0)
                ? 'bg-slate-100 text-slate-500'
                : ($good ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700');
            $sym = $up ? '▲' : ($v < 0 ? '▼' : '·');
            return [$sym . ' ' . ($v > 0 ? '+' : '') . number_format($v, 1) . $unit, $cls];
        };
        $heroCards = [
            ['label' => 'Tasks completed', 'value' => $hero['current']['completed'], 'fmt' => fn($v) => number_format($v),
             'delta' => $deltaPill($hero['delta']['completed'], '%')],
            ['label' => 'On-time rate', 'value' => $hero['current']['on_time_rate'], 'fmt' => fn($v) => $v === null ? '—' : $v.'%',
             'delta' => $deltaPill($hero['delta']['on_time'], ' pts')],
            ['label' => 'Σ KPI earned', 'value' => $hero['current']['kpi_total'], 'fmt' => fn($v) => number_format($v, 1),
             'delta' => $deltaPill($hero['delta']['kpi'], '%')],
            ['label' => 'Avg delay (wd)', 'value' => $hero['current']['avg_delay'], 'fmt' => fn($v) => $v === null ? '—' : ($v > 0 ? '+'.number_format($v,2) : number_format($v,2)),
             'delta' => $deltaPill($hero['delta']['avg_delay'], ' wd', true)],
        ];
    @endphp

    <section class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4 mb-6">
        @foreach($heroCards as $i => $card)
            <div class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-4 sm:p-5 relative overflow-hidden">
                <div class="text-[10px] uppercase tracking-[0.22em] text-slate-500">{{ $card['label'] }}</div>
                <div class="mt-2 text-3xl sm:text-4xl font-semibold tabular-nums tracking-tight leading-none">
                    {{ ($card['fmt'])($card['value']) }}
                </div>
                <div class="mt-2 flex items-center justify-between">
                    <span class="text-[10px] text-slate-400">vs prev period</span>
                    <span class="text-[10px] px-2 py-0.5 rounded-full {{ $card['delta'][1] }}">{{ $card['delta'][0] }}</span>
                </div>
                <div class="absolute -bottom-10 -right-10 h-24 w-24 rounded-full bg-gradient-to-br from-indigo-200/60 to-violet-100/0 blur-2xl pointer-events-none"></div>
            </div>
        @endforeach
    </section>

    {{-- ============ Throughput chart ============ --}}
    @php
        $tp = $throughput['points'];
        $w = 720; $h = 180;
        $padL = 32; $padR = 12; $padT = 16; $padB = 26;
        $innerW = $w - $padL - $padR;
        $innerH = $h - $padT - $padB;
        $count = max(count($tp), 1);
        $maxY = max(1, collect($tp)->flatMap(fn ($p) => [$p['created'], $p['completed']])->max());
        $step = $count > 1 ? $innerW / ($count - 1) : 0;
        $xy = function ($i, $v) use ($padL, $padT, $innerH, $maxY, $step) {
            return [$padL + $i * $step, $padT + $innerH - ($v / $maxY) * $innerH];
        };
        $createdPoly = '';
        $completedPoly = '';
        $createdArea  = '';
        $completedArea = '';
        foreach ($tp as $i => $p) {
            [$cx, $cy]   = $xy($i, $p['created']);
            [$dx, $dy]   = $xy($i, $p['completed']);
            $createdPoly  .= sprintf('%.1f,%.1f ', $cx, $cy);
            $completedPoly.= sprintf('%.1f,%.1f ', $dx, $dy);
        }
        $createdArea   = sprintf('%.1f,%.1f ', $padL, $padT + $innerH) . trim($createdPoly)   . sprintf(' %.1f,%.1f', $padL + ($count-1)*$step, $padT + $innerH);
        $completedArea = sprintf('%.1f,%.1f ', $padL, $padT + $innerH) . trim($completedPoly) . sprintf(' %.1f,%.1f', $padL + ($count-1)*$step, $padT + $innerH);

        // Sparse x-axis ticks — at most ~8 labels.
        $tickEvery = max(1, (int) ceil($count / 8));
    @endphp

    <section class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-5 sm:p-6 mb-6">
        <header class="flex items-end justify-between mb-3 gap-3 flex-wrap">
            <div>
                <h3 class="text-base font-semibold tracking-tight">Throughput</h3>
                <p class="text-xs text-slate-500">
                    Workflow tasks created vs completed
                    @if($throughput['bucket'] === 'week') per week @else per day @endif
                    across the selected window.
                </p>
            </div>
            <div class="flex items-center gap-4 text-xs">
                <div class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-indigo-500"></span> Created <span class="tabular-nums text-slate-500">({{ $fmt($throughput['totals']['created']) }})</span></div>
                <div class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-emerald-500"></span> Completed <span class="tabular-nums text-slate-500">({{ $fmt($throughput['totals']['completed']) }})</span></div>
            </div>
        </header>

        <div class="w-full overflow-x-auto">
            <svg viewBox="0 0 {{ $w }} {{ $h }}" class="min-w-[640px] w-full h-44">
                <defs>
                    <linearGradient id="rep-created-fill" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#6366f1" stop-opacity="0.30"/>
                        <stop offset="100%" stop-color="#6366f1" stop-opacity="0"/>
                    </linearGradient>
                    <linearGradient id="rep-done-fill" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#10b981" stop-opacity="0.30"/>
                        <stop offset="100%" stop-color="#10b981" stop-opacity="0"/>
                    </linearGradient>
                </defs>

                {{-- gridlines --}}
                @for($g = 0; $g <= 4; $g++)
                    @php $y = $padT + ($innerH * $g / 4); $val = round($maxY * (1 - $g/4)); @endphp
                    <line x1="{{ $padL }}" x2="{{ $w - $padR }}" y1="{{ $y }}" y2="{{ $y }}" stroke="#e2e8f0" stroke-dasharray="2 3"/>
                    <text x="{{ $padL - 6 }}" y="{{ $y + 3 }}" text-anchor="end" font-size="9" fill="#94a3b8">{{ $val }}</text>
                @endfor

                {{-- area fills --}}
                <polygon points="{{ $createdArea }}" fill="url(#rep-created-fill)" />
                <polygon points="{{ $completedArea }}" fill="url(#rep-done-fill)" />

                {{-- lines --}}
                <polyline points="{{ trim($createdPoly) }}" fill="none" stroke="#6366f1" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>
                <polyline points="{{ trim($completedPoly) }}" fill="none" stroke="#10b981" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>

                {{-- x-axis labels --}}
                @foreach($tp as $i => $p)
                    @if($i % $tickEvery === 0 || $i === $count - 1)
                        @php [$tx,] = $xy($i, 0); @endphp
                        <text x="{{ $tx }}" y="{{ $h - 8 }}" text-anchor="middle" font-size="9" fill="#94a3b8">{{ $p['short'] }}</text>
                    @endif
                @endforeach
            </svg>
        </div>
    </section>

    {{-- ============ Portfolio totals + status mix donut + method mix donut ============ --}}
    @php
        // Donut helper — generates conic-gradient string + legend rows.
        $donut = function (array $slices, string $valueKey = 'count') {
            $total = max(array_sum(array_column($slices, $valueKey)), 1);
            $acc = 0; $stops = [];
            foreach ($slices as $s) {
                $start = $acc / $total * 100;
                $acc  += $s[$valueKey];
                $end   = $acc / $total * 100;
                $stops[] = $s['color'] . ' ' . $start . '% ' . $end . '%';
            }
            return [
                'css'   => 'conic-gradient(' . implode(', ', $stops) . ')',
                'total' => $total,
            ];
        };
        $statusDonut = $donut($statusMix);
        $methodSlices = array_map(fn ($r) => ['key' => $r['method'], 'label' => $r['method'], 'color' => $r['color'], 'count' => max((float)$r['hours'], 0.01)], $methodMix);
        $methodDonut  = $donut($methodSlices);
    @endphp

    <section class="grid grid-cols-1 lg:grid-cols-3 gap-4 sm:gap-5 mb-6">
        {{-- Lifecycle column --}}
        <div class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-5 sm:p-6">
            <header class="mb-3">
                <h3 class="text-sm font-semibold tracking-tight">Task lifecycle (snapshot)</h3>
                <p class="text-[11px] text-slate-500">Where every task in the system sits right now. Locked + Open + In progress + Done sums to total.</p>
            </header>
            @php
                $lifecycle = [
                    ['label' => 'Locked',      'val' => $totals['locked'],      'color' => 'bg-amber-400',   'text' => 'text-amber-700'],
                    ['label' => 'Open',        'val' => $totals['open'],        'color' => 'bg-indigo-500',  'text' => 'text-indigo-700'],
                    ['label' => 'In progress', 'val' => $totals['in_progress'], 'color' => 'bg-violet-500',  'text' => 'text-violet-700'],
                    ['label' => 'Done',        'val' => $totals['done'],        'color' => 'bg-emerald-500', 'text' => 'text-emerald-700'],
                ];
                $sum = max(array_sum(array_column($lifecycle, 'val')), 1);
            @endphp
            <div class="flex items-baseline justify-between mb-2">
                <div class="text-3xl font-semibold tabular-nums">{{ number_format($totals['total']) }}</div>
                <div class="text-[10px] uppercase tracking-widest text-slate-400">total tasks</div>
            </div>
            <div class="h-3 rounded-full overflow-hidden flex bg-slate-100">
                @foreach($lifecycle as $row)
                    @php $pct = $row['val'] / $sum * 100; @endphp
                    <div class="{{ $row['color'] }} h-full" style="width: {{ $pct }}%" title="{{ $row['label'] }}: {{ $row['val'] }}"></div>
                @endforeach
            </div>
            <ul class="mt-3 space-y-1.5 text-xs">
                @foreach($lifecycle as $row)
                    <li class="flex items-center gap-2">
                        <span class="h-2.5 w-2.5 rounded-full {{ $row['color'] }}"></span>
                        <span class="text-slate-600 flex-1">{{ $row['label'] }}</span>
                        <span class="tabular-nums font-medium {{ $row['text'] }}">{{ number_format($row['val']) }}</span>
                    </li>
                @endforeach
                <li class="flex items-center gap-2 pt-2 mt-2 border-t border-slate-100">
                    <span class="h-2.5 w-2.5 rounded-full bg-rose-500"></span>
                    <span class="text-slate-600 flex-1">Overdue (health · overlaps live + done)</span>
                    <span class="tabular-nums font-medium text-rose-700">{{ number_format($totals['overdue']) }}</span>
                </li>
            </ul>
        </div>

        {{-- Project mix donut --}}
        <div class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-5 sm:p-6">
            <header class="mb-3">
                <h3 class="text-sm font-semibold tracking-tight">Project mix</h3>
                <p class="text-[11px] text-slate-500">Snapshot of every project by status.</p>
            </header>
            <div class="flex items-center gap-4">
                <div class="relative h-32 w-32 rounded-full" style="background: {{ $statusDonut['css'] }}">
                    <div class="absolute inset-3 rounded-full bg-white flex flex-col items-center justify-center">
                        <span class="text-2xl font-semibold tabular-nums">{{ $statusDonut['total'] }}</span>
                        <span class="text-[9px] uppercase tracking-widest text-slate-400">projects</span>
                    </div>
                </div>
                <ul class="flex-1 space-y-1.5 text-xs">
                    @foreach($statusMix as $s)
                        <li class="flex items-center gap-2">
                            <span class="h-2.5 w-2.5 rounded-full" style="background: {{ $s['color'] }}"></span>
                            <span class="text-slate-600 flex-1">{{ $s['label'] }}</span>
                            <span class="tabular-nums font-medium">{{ $s['count'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>

        {{-- TSR method mix donut (period-scoped) --}}
        <div class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-5 sm:p-6">
            <header class="mb-3">
                <h3 class="text-sm font-semibold tracking-tight">Time by TSR method</h3>
                <p class="text-[11px] text-slate-500">Share of completed-task client-hours in the window, grouped by method.</p>
            </header>
            @if(count($methodMix) === 0)
                <div class="py-10 text-center text-xs text-slate-400">No completed work in this window yet.</div>
            @else
                <div class="flex items-center gap-4">
                    <div class="relative h-32 w-32 rounded-full" style="background: {{ $methodDonut['css'] }}">
                        <div class="absolute inset-3 rounded-full bg-white flex flex-col items-center justify-center">
                            <span class="text-2xl font-semibold tabular-nums">{{ $fmt(array_sum(array_column($methodMix, 'hours')), 0) }}</span>
                            <span class="text-[9px] uppercase tracking-widest text-slate-400">client h</span>
                        </div>
                    </div>
                    <ul class="flex-1 space-y-1.5 text-xs">
                        @foreach($methodMix as $m)
                            <li class="flex items-center gap-2">
                                <span class="h-2.5 w-2.5 rounded-full" style="background: {{ $m['color'] }}"></span>
                                <span class="text-slate-600 flex-1 truncate">{{ $m['method'] }}</span>
                                <span class="tabular-nums text-slate-500">{{ $fmt($m['hours'], 1) }}h</span>
                                <span class="tabular-nums text-[10px] text-slate-400 w-10 text-right">{{ $m['pct'] }}%</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </section>

    {{-- ============ Workload by engineer (period-scoped) ============ --}}
    @php
        $maxKpi = max($workload->max('total_kpi') ?: 1, 1);
    @endphp
    <section class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-5 sm:p-6 mb-6">
        <header class="flex items-end justify-between mb-4 gap-3 flex-wrap">
            <div>
                <h3 class="text-base font-semibold tracking-tight">Workload by engineer</h3>
                <p class="text-xs text-slate-500">KPI earned + still on the plate within the window. Stacked: <span class="text-emerald-600">done</span> over <span class="text-indigo-600">open / in progress</span>.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">{{ $workload->count() }} engineers in window</span>
        </header>
        @if($workload->isEmpty())
            <div class="py-10 text-center text-sm text-slate-400">Nothing assigned in this window.</div>
        @else
            <ul class="space-y-2.5">
                @foreach($workload as $w)
                    @php
                        $totalPct = $w['total_kpi'] / $maxKpi * 100;
                        $donePct  = $w['total_kpi'] > 0 ? $w['done_kpi']  / $w['total_kpi'] * 100 : 0;
                        $openPct  = 100 - $donePct;
                    @endphp
                    <li class="grid grid-cols-12 gap-2 items-center">
                        <div class="col-span-3 min-w-0">
                            <div class="text-sm font-medium truncate">{{ $w['name'] }}</div>
                            <div class="text-[10px] uppercase tracking-wide text-slate-400">{{ $w['role'] }}</div>
                        </div>
                        <div class="col-span-7">
                            <div class="h-3 rounded-full bg-slate-100 overflow-hidden">
                                <div class="h-full flex" style="width: {{ $totalPct }}%">
                                    <div class="bg-emerald-500" style="width: {{ $donePct }}%"></div>
                                    <div class="bg-indigo-500" style="width: {{ $openPct }}%"></div>
                                </div>
                            </div>
                            <div class="text-[10px] text-slate-400 mt-0.5 tabular-nums flex gap-3">
                                <span><span class="text-emerald-600 font-medium">{{ $w['done_count'] }}</span> done</span>
                                <span><span class="text-indigo-600 font-medium">{{ $w['open_count'] }}</span> open</span>
                            </div>
                        </div>
                        <div class="col-span-2 text-right tabular-nums">
                            <div class="text-sm font-semibold">{{ $fmt($w['total_kpi'], 1) }}</div>
                            <div class="text-[10px] text-slate-400">KPI</div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- ============ Client portfolio ============ --}}
    <section class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm overflow-hidden mb-6">
        <header class="flex items-end justify-between gap-3 p-5 sm:p-6 pb-3">
            <div>
                <h3 class="text-base font-semibold tracking-tight">Client portfolio</h3>
                <p class="text-xs text-slate-500">Roll-up across every client — ranked by overdue task count so the watchlist is on top.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">{{ $clients->count() }} clients</span>
        </header>
        <div class="overflow-x-auto">
            <table class="w-full text-sm min-w-[820px]">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-left">Client</th>
                        <th class="px-3 py-2 text-left">Priority</th>
                        <th class="px-3 py-2 text-right">Projects (active / total)</th>
                        <th class="px-3 py-2 text-right">Tasks (done / total)</th>
                        <th class="px-3 py-2 text-right">Client h</th>
                        <th class="px-3 py-2 text-right">Avg delay</th>
                        <th class="px-3 py-2 text-right">Overdue</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($clients as $c)
                        <tr class="border-t border-slate-100 hover:bg-slate-50/60">
                            <td class="px-3 py-2 font-medium">{{ $c['name'] }}</td>
                            <td class="px-3 py-2">
                                <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide {{ $priorityBadge[$c['priority']] ?? 'bg-slate-100 text-slate-500' }}">
                                    {{ $c['priority'] }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                <span class="text-violet-700 font-medium">{{ $c['active_projects'] }}</span>
                                <span class="text-slate-400"> / {{ $c['projects'] }}</span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                <span class="text-emerald-700 font-medium">{{ $c['done'] }}</span>
                                <span class="text-slate-400"> / {{ $c['tasks'] }}</span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums text-slate-600">{{ $fmt($c['hours'], 1) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums {{ $delayClass($c['avg_delay']) }}">
                                {{ $c['avg_delay'] === null ? '—' : $signed($c['avg_delay'], 2) }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                @if($c['overdue'] > 0)
                                    <span class="px-2 py-0.5 rounded-full text-[10px] bg-rose-100 text-rose-700">{{ $c['overdue'] }}</span>
                                @else
                                    <span class="text-slate-300">0</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-400">No clients yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    {{-- ============ Project health ============ --}}
    <section class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm overflow-hidden mb-6">
        <header class="flex items-end justify-between gap-3 p-5 sm:p-6 pb-3">
            <div>
                <h3 class="text-base font-semibold tracking-tight">Project health</h3>
                <p class="text-xs text-slate-500">Active / on-hold projects. Sorted by overdue tasks then worst-task delay.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">{{ $projects->count() }} projects</span>
        </header>
        <div class="overflow-x-auto">
            <table class="w-full text-sm min-w-[940px]">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-left">Project</th>
                        <th class="px-3 py-2 text-left">Client</th>
                        <th class="px-3 py-2 text-left">Status</th>
                        <th class="px-3 py-2 text-left">Priority</th>
                        <th class="px-3 py-2 text-left w-56">Progress</th>
                        <th class="px-3 py-2 text-right">Client h</th>
                        <th class="px-3 py-2 text-right">Avg delay</th>
                        <th class="px-3 py-2 text-right">Worst delay</th>
                        <th class="px-3 py-2 text-right">Overdue</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($projects as $p)
                        <tr class="border-t border-slate-100 hover:bg-slate-50/60">
                            <td class="px-3 py-2 font-medium">
                                <a href="/projects-page/{{ $p['id'] }}" class="text-indigo-600 hover:underline">{{ $p['name'] }}</a>
                            </td>
                            <td class="px-3 py-2 text-slate-600">{{ $p['client'] ?? '—' }}</td>
                            <td class="px-3 py-2">
                                <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide {{ $statusBadge[$p['status']] ?? 'bg-slate-100 text-slate-500' }}">
                                    {{ str_replace('_', ' ', $p['status']) }}
                                </span>
                            </td>
                            <td class="px-3 py-2">
                                <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide {{ $priorityBadge[$p['priority']] ?? 'bg-slate-100 text-slate-500' }}">
                                    {{ $p['priority'] }}
                                </span>
                            </td>
                            <td class="px-3 py-2">
                                <div class="flex items-center gap-2">
                                    <div class="flex-1 h-2.5 rounded-full bg-slate-100 overflow-hidden">
                                        <div class="h-full bg-gradient-to-r from-indigo-500 to-emerald-500" style="width: {{ $p['progress'] }}%"></div>
                                    </div>
                                    <span class="text-[10px] tabular-nums text-slate-500 w-14 text-right">{{ $p['done'] }}/{{ $p['total'] }} · {{ $p['progress'] }}%</span>
                                </div>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums text-slate-600">{{ $fmt($p['hours'], 1) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums {{ $delayClass($p['avg_delay']) }}">
                                {{ $p['avg_delay'] === null ? '—' : $signed($p['avg_delay'], 2) }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums {{ $p['max_delay'] > 0 ? 'text-rose-600' : 'text-slate-400' }}">
                                {{ $p['max_delay'] > 0 ? '+'.number_format($p['max_delay'], 1) : '—' }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                @if($p['overdue'] > 0)
                                    <span class="px-2 py-0.5 rounded-full text-[10px] bg-rose-100 text-rose-700">{{ $p['overdue'] }}</span>
                                @else
                                    <span class="text-slate-300">0</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="py-10 text-center text-slate-400">No active projects.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    {{-- ============ Case-change request stats ============ --}}
    <section class="grid grid-cols-1 lg:grid-cols-5 gap-4 sm:gap-5 mb-6">
        <div class="lg:col-span-3 bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-5 sm:p-6">
            <header class="mb-3">
                <h3 class="text-sm font-semibold tracking-tight">Case-change requests</h3>
                <p class="text-[11px] text-slate-500">Engineers asking to flip a task to edit / redesign in the window, and what reviewers decided.</p>
            </header>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                @php
                    $cr = $caseRequests;
                    $cards = [
                        ['label' => 'Filed',     'val' => $cr['total'],        'tone' => 'text-slate-700'],
                        ['label' => 'Approved',  'val' => $cr['approved'],     'tone' => 'text-emerald-700'],
                        ['label' => 'Rejected',  'val' => $cr['rejected'],     'tone' => 'text-rose-700'],
                        ['label' => 'Pending now','val' => $cr['pending_now'], 'tone' => 'text-amber-700'],
                    ];
                @endphp
                @foreach($cards as $c)
                    <div class="rounded-2xl bg-slate-50 px-3 py-3">
                        <div class="text-[10px] uppercase tracking-widest text-slate-500">{{ $c['label'] }}</div>
                        <div class="mt-1 text-2xl font-semibold tabular-nums {{ $c['tone'] }}">{{ $c['val'] }}</div>
                    </div>
                @endforeach
            </div>
            <div class="mt-4 flex items-center gap-4 text-xs">
                <div class="flex-1">
                    <div class="text-[10px] uppercase tracking-widest text-slate-500 mb-1">Target case (filed in window)</div>
                    <div class="h-2.5 rounded-full bg-slate-100 overflow-hidden flex">
                        @php
                            $tw = max($cr['by_target']['edit'] + $cr['by_target']['redesign'], 1);
                            $editPct = $cr['by_target']['edit'] / $tw * 100;
                            $redPct  = $cr['by_target']['redesign'] / $tw * 100;
                        @endphp
                        <div class="bg-amber-400 h-full" style="width: {{ $editPct }}%" title="edit"></div>
                        <div class="bg-rose-500 h-full"  style="width: {{ $redPct }}%"  title="redesign"></div>
                    </div>
                    <div class="text-[10px] text-slate-400 mt-1 flex gap-3">
                        <span><span class="font-medium text-amber-600">{{ $cr['by_target']['edit'] }}</span> edit</span>
                        <span><span class="font-medium text-rose-600">{{ $cr['by_target']['redesign'] }}</span> redesign</span>
                    </div>
                </div>
                <div class="text-right">
                    <div class="text-[10px] uppercase tracking-widest text-slate-500">Approval rate</div>
                    <div class="text-2xl font-semibold tabular-nums text-slate-800">{{ $cr['approval_rate'] === null ? '—' : $cr['approval_rate'].'%' }}</div>
                </div>
            </div>
        </div>

        {{-- Quick portfolio chips alongside --}}
        <div class="lg:col-span-2 bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-5 sm:p-6">
            <header class="mb-3">
                <h3 class="text-sm font-semibold tracking-tight">At a glance</h3>
                <p class="text-[11px] text-slate-500">Current portfolio. Numbers ignore the period filter — they describe the system as-is.</p>
            </header>
            @php
                $glance = [
                    ['label' => 'Total tasks',  'val' => $totals['total'],   'icon' => 'M4 6h16M4 12h16M4 18h16'],
                    ['label' => 'Overdue',      'val' => $totals['overdue'], 'icon' => 'M12 8v4l3 2m6-2a9 9 0 11-18 0 9 9 0 0118 0z',  'tone' => 'rose'],
                    ['label' => 'In progress',  'val' => $totals['in_progress'], 'icon' => 'M13 2L3 14h7l-1 8 10-12h-7l1-8z',           'tone' => 'violet'],
                    ['label' => 'Locked',       'val' => $totals['locked'],  'icon' => 'M5 11V7a4 4 0 118 0v4M5 11h8a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2z', 'tone' => 'amber'],
                ];
                $toneMap = [
                    'rose'   => 'bg-rose-50 text-rose-700 ring-rose-100',
                    'violet' => 'bg-violet-50 text-violet-700 ring-violet-100',
                    'amber'  => 'bg-amber-50 text-amber-700 ring-amber-100',
                ];
            @endphp
            <ul class="space-y-2">
                @foreach($glance as $g)
                    @php $tone = $toneMap[$g['tone'] ?? null] ?? 'bg-slate-50 text-slate-700 ring-slate-100'; @endphp
                    <li class="flex items-center gap-3 px-3 py-2.5 rounded-xl ring-1 {{ $tone }}">
                        <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $g['icon'] }}"/></svg>
                        <span class="text-xs flex-1">{{ $g['label'] }}</span>
                        <span class="tabular-nums font-semibold">{{ number_format($g['val']) }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- ============ Employee performance (lifetime) ============ --}}
    <section class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm overflow-hidden mb-6">
        <header class="flex items-end justify-between gap-3 p-5 sm:p-6 pb-3">
            <div>
                <h3 class="text-base font-semibold tracking-tight">Employee performance · lifetime</h3>
                <p class="text-xs text-slate-500">Ranked by total KPI earned. On-time rate is over finished tasks only. Doesn't honor the period filter — this is a career snapshot.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">{{ count($employees) }} engineers</span>
        </header>

        <div class="overflow-x-auto">
            <table class="w-full text-sm min-w-[860px]">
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
                            <td class="px-3 py-2 text-right tabular-nums {{ $delayClass($row['avg_delay']) }}">
                                @if($row['avg_delay'] === null) — @else {{ $signed($row['avg_delay'], 2) }} @endif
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
    <section class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm overflow-hidden mb-6">
        <header class="flex items-end justify-between gap-3 p-5 sm:p-6 pb-3">
            <div>
                <h3 class="text-base font-semibold tracking-tight">Most delayed tasks</h3>
                <p class="text-xs text-slate-500">Live tasks (or recently finished) whose engineer-actual finish beats the client-promised finish by the most working days.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">top {{ count($topDelays) }}</span>
        </header>

        <div class="overflow-x-auto">
            <table class="w-full text-sm min-w-[820px]">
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
                                <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide {{ $statusBadge[$row['status']] ?? 'bg-slate-100 text-slate-600' }}">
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
    <section class="bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm overflow-hidden mb-6">
        <header class="flex items-end justify-between gap-3 p-5 sm:p-6 pb-3">
            <div>
                <h3 class="text-base font-semibold tracking-tight">TSRs that consistently overrun</h3>
                <p class="text-xs text-slate-500">Average delay across every completed run of a TSR, filtered to ≥ 3 finished runs. Case mix shows whether the TSR is mostly being treated as Normal / edit / redesign — high redesign share usually explains the overrun.</p>
            </div>
            <span class="text-[11px] text-slate-400 tabular-nums">top {{ count($tsrOverruns) }}</span>
        </header>

        <div class="overflow-x-auto">
            <table class="w-full text-sm min-w-[820px]">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-left">#</th>
                        <th class="px-3 py-2 text-left">TSR</th>
                        <th class="px-3 py-2 text-right">Baseline h</th>
                        <th class="px-3 py-2 text-right">Completed</th>
                        <th class="px-3 py-2 text-left w-44">Case mix</th>
                        <th class="px-3 py-2 text-right">Late runs</th>
                        <th class="px-3 py-2 text-right">Late rate</th>
                        <th class="px-3 py-2 text-right">Avg delay (wd)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($tsrOverruns as $i => $row)
                        @php
                            $mixTotal = max($row['normal'] + $row['edit'] + $row['redesign'], 1);
                            $nP = $row['normal']   / $mixTotal * 100;
                            $eP = $row['edit']     / $mixTotal * 100;
                            $rP = $row['redesign'] / $mixTotal * 100;
                        @endphp
                        <tr class="border-t border-slate-100 hover:bg-slate-50/60">
                            <td class="px-3 py-2 tabular-nums text-slate-400">{{ $i + 1 }}</td>
                            <td class="px-3 py-2 font-medium">{{ $row['name'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums text-slate-600">{{ $row['baseline_hours'] ?? '—' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $row['completed'] }}</td>
                            <td class="px-3 py-2">
                                <div class="flex items-center gap-2">
                                    <div class="flex-1 h-2 rounded-full bg-slate-100 overflow-hidden flex" title="N {{ $row['normal'] }} · E {{ $row['edit'] }} · R {{ $row['redesign'] }}">
                                        <div class="bg-slate-400" style="width: {{ $nP }}%"></div>
                                        <div class="bg-amber-400" style="width: {{ $eP }}%"></div>
                                        <div class="bg-rose-500" style="width: {{ $rP }}%"></div>
                                    </div>
                                    <span class="text-[10px] text-slate-400 tabular-nums">{{ $row['normal'] }}/{{ $row['edit'] }}/{{ $row['redesign'] }}</span>
                                </div>
                            </td>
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
                        <tr><td colspan="8" class="py-10 text-center text-slate-400">Not enough completed runs to rank TSRs yet (need ≥ 3 finished tasks per TSR).</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

</x-layout>
