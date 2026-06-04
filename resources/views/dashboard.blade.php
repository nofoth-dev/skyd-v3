@php
    use App\Models\Project;
    use App\Models\WorkflowTask;
    use App\Models\client as ClientModel;
    use App\Models\WorkflowTemplate;

    $me = auth()->user();
    $hour = (int) now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');

    $stats = [
        'projects' => Project::count(),
        'active'   => Project::whereIn('status', ['in_progress', 'waiting'])->count(),
        'clients'  => ClientModel::count(),
        'overdue'  => WorkflowTask::where('delay_working_days', '>', 0)->count(),
    ];

    // sparkline placeholder data — last 7 working-day slices of new tasks.
    // Use Carbon-side bucketing instead of `selectRaw('DATE(...)')` so this
    // stays portable across MySQL/Postgres/SQLite. Pull each task's
    // created_at and bucket in PHP — 7 days of WorkflowTask is small enough
    // that the in-memory grouping is cheaper than a DB-specific function.
    $sparkSource = WorkflowTask::query()
        ->where('created_at', '>=', now()->subDays(7))
        ->pluck('created_at');
    $sparkBuckets = $sparkSource
        ->groupBy(fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('Y-m-d'))
        ->map(fn ($g) => $g->count())
        ->sortKeys();
    $spark = $sparkBuckets->values()->toArray();
    while (count($spark) < 7) array_unshift($spark, 0);

    $statusBreakdown = Project::query()
        ->selectRaw('status, count(*) as c')
        ->groupBy('status')->pluck('c', 'status');
    $statuses = ['in_progress', 'waiting', 'done', 'hold', 'declined'];
    $statusTotals = collect($statuses)->mapWithKeys(fn ($s) => [$s => (int) ($statusBreakdown[$s] ?? 0)]);
    $statusTotal = max($statusTotals->sum(), 1);

    $statusMeta = [
        'in_progress' => ['label' => 'In progress', 'color' => '#6366f1'],
        'waiting'     => ['label' => 'Waiting',     'color' => '#f59e0b'],
        'done'        => ['label' => 'Done',        'color' => '#10b981'],
        'hold'        => ['label' => 'Hold',        'color' => '#eab308'],
        'declined'    => ['label' => 'Declined',    'color' => '#94a3b8'],
    ];

    // "Actionable" = anything the user can actually move forward on right
    // now. That's: main tasks they own in open/in_progress, PLUS subtasks
    // they own in open/in_progress (subtasks ARE the work for any phase
    // that has them — counting only main tasks misled engineers like Layla
    // who own a phase but no subtask, or Eman who owns 2 open subtasks
    // under a parent assigned to someone else). Locked items don't count
    // — the user can't touch them yet.
    $myOpen = 0;
    if ($me) {
        $myOpen += WorkflowTask::where('assigned_to', $me->id)
            ->whereIn('status', ['open', 'in_progress'])
            ->count();
        $myOpen += \App\Models\Subtask::where('assigned_to', $me->id)
            ->whereIn('status', ['open', 'in_progress'])
            ->count();
    }

    $recent = WorkflowTask::with(['assignee', 'workflow.project.client', 'tsr'])
        ->whereNotNull('assigned_date')
        ->latest('updated_at')->limit(6)->get();

    $templates = WorkflowTemplate::where('is_active', true)->withCount('tasks', 'workflows')->orderBy('name')->get();
@endphp

<x-layout heading="Dashboard" subheading="{{ $greeting }}, {{ $me?->name ?? 'there' }}.">

    {{-- ============ Hero ============ --}}
    <section class="lift-in relative overflow-hidden rounded-[2rem] bg-slate-950 text-white p-6 sm:p-10 mb-8 ring-1 ring-white/5">
        {{-- Animated aurora + drifting orbs --}}
        <div class="absolute inset-0 aurora-anim opacity-95 pointer-events-none"></div>
        <div class="absolute -top-32 -right-24 h-80 w-80 rounded-full bg-violet-500/35 blur-3xl float-y" style="animation-delay:-2s"></div>
        <div class="absolute -bottom-24 -left-24 h-80 w-80 rounded-full bg-indigo-500/35 blur-3xl float-y"></div>
        <div class="absolute top-1/3 right-1/3 h-44 w-44 rounded-full bg-fuchsia-500/25 blur-3xl float-y" style="animation-delay:-5s"></div>

        {{-- Conic mesh sweep + film grain --}}
        <div class="absolute -top-32 -right-32 h-[28rem] w-[28rem] rounded-full mesh-conic pointer-events-none"></div>
        <div class="grain rounded-[2rem]"></div>

        <div class="relative grid grid-cols-1 md:grid-cols-12 gap-6 md:gap-8 items-center">
            <div class="md:col-span-7">
                <div class="inline-flex items-center gap-2 text-[11px] uppercase tracking-[0.2em] text-indigo-100/80 mb-4 px-2.5 py-1 rounded-full bg-white/5 border border-white/10">
                    <span class="relative flex h-2 w-2">
                        <span class="absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-70 ring-pulse"></span>
                        <span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-300"></span>
                    </span>
                    Live · {{ now()->format('l, d M Y') }}
                </div>

                <h2 class="text-3xl sm:text-5xl font-semibold tracking-tight leading-[1.05]">
                    {{ $greeting }},
                    <span class="text-gradient">{{ explode(' ', $me?->name ?? 'there')[0] }}</span>.
                </h2>
                <p class="mt-3 text-sm sm:text-base text-slate-300 max-w-2xl">
                    @if($myOpen > 0)
                        You have <span class="font-semibold text-white tabular-nums">{{ $myOpen }}</span>
                        open task{{ $myOpen === 1 ? '' : 's' }} on your plate.
                        Stay sharp — the workflow waits on no one.
                    @else
                        No open tasks assigned to you right now — a perfect window to plan ahead.
                    @endif
                </p>

                <div class="mt-7 flex flex-wrap gap-2.5">
                    <a href="{{ route('sheet') }}"
                       class="shine inline-flex items-center gap-2 text-sm font-semibold rounded-xl bg-white text-slate-900 px-5 py-2.5 hover:scale-[1.03] active:scale-100 transition shadow-[0_8px_30px_-8px_rgba(255,255,255,0.45)]">
                        Open my queue
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    </a>
                    <a href="{{ route('crm') }}"
                       class="inline-flex items-center gap-2 text-sm font-medium rounded-xl glass-strong text-white px-5 py-2.5 hover:bg-white/10 transition">
                        Browse CRM
                    </a>
                    @if($isReviewer ?? auth()->user()?->hasRole('admin','pm'))
                        <a href="{{ route('approvals.page') }}"
                           class="inline-flex items-center gap-2 text-sm font-medium rounded-xl bg-amber-500/15 text-amber-200 ring-1 ring-amber-300/30 px-5 py-2.5 hover:bg-amber-500/25 transition">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            Approvals
                        </a>
                    @endif
                </div>
            </div>

            {{-- Live trend panel — glass card with sparkline + KPI dial. --}}
            <div class="md:col-span-5 md:justify-self-end w-full">
                <div class="relative rounded-2xl glass-strong p-5 overflow-hidden">
                    <div class="flex items-center justify-between">
                        <div>
                            <div class="text-[10px] uppercase tracking-[0.25em] text-slate-200/70">Tasks · last 7 days</div>
                            <div class="mt-1 text-4xl font-semibold tabular-nums tracking-tight text-white counter-pop">{{ array_sum($spark) }}</div>
                        </div>
                        <div class="h-12 w-12 rounded-2xl bg-gradient-to-br from-indigo-400 via-violet-500 to-fuchsia-500 flex items-center justify-center shadow-lg shadow-violet-500/30 float-y">
                            <svg class="h-5 w-5 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 17l6-6 4 4 8-8"/></svg>
                        </div>
                    </div>
                    @php
                        $w = 240; $h = 72; $max = max($spark) ?: 1;
                        $step = $w / max(count($spark) - 1, 1);
                        $points = collect($spark)->map(fn ($v, $i) => sprintf('%.1f,%.1f', $i * $step, $h - ($v / $max) * ($h - 8)))->implode(' ');
                    @endphp
                    <svg viewBox="0 0 {{ $w }} {{ $h }}" class="mt-3 w-full h-16">
                        <defs>
                            <linearGradient id="sg" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stop-color="#a78bfa" stop-opacity="0.65"/>
                                <stop offset="100%" stop-color="#a78bfa" stop-opacity="0"/>
                            </linearGradient>
                            <linearGradient id="sl" x1="0" y1="0" x2="1" y2="0">
                                <stop offset="0%"   stop-color="#818cf8"/>
                                <stop offset="50%"  stop-color="#c4b5fd"/>
                                <stop offset="100%" stop-color="#f9a8d4"/>
                            </linearGradient>
                        </defs>
                        <polygon points="0,{{ $h }} {{ $points }} {{ $w }},{{ $h }}" fill="url(#sg)"/>
                        <polyline points="{{ $points }}" fill="none" stroke="url(#sl)" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </div>
            </div>
        </div>
    </section>

    {{-- KPI bento: bigger numbers, glow chip per tone, spotlight follows the
         cursor, decorative blur orb in the corner. Stacks 2×2 on mobile,
         four-up on lg. --}}
    <section class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4 mb-6">
        @php
            $kpis = [
                ['label' => 'Projects',   'value' => $stats['projects'], 'icon' => 'M3 7a2 2 0 012-2h4l2 3h8a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V7z',           'tone' => 'from-sky-400 to-indigo-500',     'glow' => 'glow-indigo'],
                ['label' => 'Active',     'value' => $stats['active'],   'icon' => 'M13 2L3 14h7l-1 8 10-12h-7l1-8z',                                                    'tone' => 'from-emerald-400 to-teal-500',   'glow' => 'glow-emerald'],
                ['label' => 'Clients',    'value' => $stats['clients'],  'icon' => 'M16 11a4 4 0 10-8 0 4 4 0 008 0zM4 21a8 8 0 0116 0',                                  'tone' => 'from-indigo-400 to-violet-500',  'glow' => 'glow-violet'],
                ['label' => 'Overdue',    'value' => $stats['overdue'],  'icon' => 'M12 8v4l3 2m6-2a9 9 0 11-18 0 9 9 0 0118 0z',                                        'tone' => 'from-rose-400 to-pink-500',      'glow' => 'glow-rose'],
            ];
        @endphp
        @foreach($kpis as $i => $k)
            <div class="lift-in lift-in-{{ $i + 1 }} bento spotlight group relative overflow-hidden p-4 sm:p-5"
                 @mousemove="$el.style.setProperty('--mx', ($event.offsetX) + 'px'); $el.style.setProperty('--my', ($event.offsetY) + 'px')"
                 x-data>
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <div class="text-[10px] uppercase tracking-[0.22em] text-slate-500">{{ $k['label'] }}</div>
                        <div class="mt-2 text-3xl sm:text-4xl lg:text-5xl font-semibold tabular-nums tracking-tight leading-none counter-pop">{{ $k['value'] }}</div>
                    </div>
                    <div class="h-11 w-11 shrink-0 rounded-2xl bg-linear-to-br {{ $k['tone'] }} text-white flex items-center justify-center {{ $k['glow'] }}">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $k['icon'] }}"/></svg>
                    </div>
                </div>
                <div class="absolute -bottom-12 -right-12 h-28 w-28 rounded-full bg-linear-to-br {{ $k['tone'] }} opacity-15 blur-3xl group-hover:opacity-30 transition"></div>
            </div>
        @endforeach
    </section>

    {{-- Insights row — donut + activity feed. Single column on mobile,
         1 / 2 split on lg. --}}
    <section class="grid grid-cols-1 lg:grid-cols-3 gap-4 sm:gap-5 mb-6">
        {{-- Donut --}}
        <div class="lift-in bento spotlight lg:col-span-1 p-5 sm:p-6"
             @mousemove="$el.style.setProperty('--mx', ($event.offsetX) + 'px'); $el.style.setProperty('--my', ($event.offsetY) + 'px')"
             x-data>
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-sm font-semibold tracking-tight">Project mix</h3>
                <span class="text-[10px] uppercase tracking-[0.22em] text-slate-400 tabular-nums">{{ $statusTotals->sum() }} total</span>
            </div>

            @php
                $cx = 70; $cy = 70; $r = 56; $circ = 2 * pi() * $r;
                $offset = 0;
                $segments = [];
                foreach ($statusTotals as $key => $count) {
                    if ($count === 0) continue;
                    $pct = $count / $statusTotal;
                    $segments[] = [
                        'color'      => $statusMeta[$key]['color'],
                        'dasharray'  => sprintf('%.2f %.2f', $pct * $circ, $circ),
                        'dashoffset' => sprintf('%.2f', -$offset * $circ),
                    ];
                    $offset += $pct;
                }
            @endphp

            <div class="flex items-center gap-5 sm:gap-6">
                <div class="relative shrink-0 morph-in">
                    <svg viewBox="0 0 140 140" class="h-32 w-32 sm:h-36 sm:w-36 -rotate-90 drop-shadow-sm">
                        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="{{ $r }}" fill="none" stroke="#eef2f7" stroke-width="14"/>
                        @foreach($segments as $seg)
                            <circle cx="{{ $cx }}" cy="{{ $cy }}" r="{{ $r }}" fill="none"
                                    stroke="{{ $seg['color'] }}" stroke-width="14"
                                    stroke-linecap="round"
                                    stroke-dasharray="{{ $seg['dasharray'] }}"
                                    stroke-dashoffset="{{ $seg['dashoffset'] }}"
                                    style="transition: stroke-dasharray 600ms ease-out"/>
                        @endforeach
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <div class="text-3xl font-semibold tabular-nums tracking-tight">{{ $statusTotals['in_progress'] ?? 0 }}</div>
                        <div class="text-[9px] uppercase tracking-[0.25em] text-slate-500">active</div>
                    </div>
                </div>

                <ul class="flex-1 space-y-1.5 text-xs">
                    @foreach($statusTotals as $key => $count)
                        <li class="flex items-center gap-2 group">
                            <span class="h-2.5 w-2.5 rounded-sm transition-transform group-hover:scale-125" style="background: {{ $statusMeta[$key]['color'] }}"></span>
                            <span class="flex-1 text-slate-600">{{ $statusMeta[$key]['label'] }}</span>
                            <span class="tabular-nums font-semibold text-slate-800">{{ $count }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>

        {{-- Activity feed --}}
        <div class="lift-in lift-in-1 bento spotlight lg:col-span-2 p-5 sm:p-6"
             @mousemove="$el.style.setProperty('--mx', ($event.offsetX) + 'px'); $el.style.setProperty('--my', ($event.offsetY) + 'px')"
             x-data>
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-sm font-semibold tracking-tight">Latest activity</h3>
                <a href="{{ route('sheet') }}" class="text-xs text-indigo-600 hover:text-indigo-800 group inline-flex items-center gap-0.5 transition">
                    Open queue
                    <svg class="h-3 w-3 transition-transform group-hover:translate-x-0.5" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                </a>
            </div>

            <ol class="relative space-y-2.5">
                <span class="absolute left-[15px] top-2 bottom-2 w-px bg-linear-to-b from-indigo-300/60 via-slate-200 to-violet-300/60"></span>
                @forelse($recent as $i => $t)
                    @php
                        $dot = match($t->status) {
                            'done'        => 'bg-emerald-500 shadow-emerald-500/50',
                            'in_progress' => 'bg-amber-500 shadow-amber-500/50',
                            'open'        => 'bg-indigo-500 shadow-indigo-500/50',
                            default       => 'bg-slate-400 shadow-slate-300/50',
                        };
                        $chip = match($t->status) {
                            'done'        => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
                            'in_progress' => 'bg-amber-50 text-amber-700 ring-amber-200',
                            'open'        => 'bg-indigo-50 text-indigo-700 ring-indigo-200',
                            'locked'      => 'bg-slate-100 text-slate-500 ring-slate-200',
                            default       => 'bg-slate-50 text-slate-500 ring-slate-200',
                        };
                    @endphp
                    <li class="relative pl-10 lift-in lift-in-{{ ($i % 5) + 1 }}">
                        <div class="absolute left-0 top-2 h-8 w-8 rounded-full bg-white border-2 border-slate-200 flex items-center justify-center shadow-sm">
                            <span class="h-2.5 w-2.5 rounded-full {{ $dot }} shadow-[0_0_0_3px_var(--tw-shadow-color)]"></span>
                        </div>
                        <a href="{{ $t->workflow?->project ? route('projects.detail', $t->workflow->project) : '#' }}"
                           class="group block bg-linear-to-br from-slate-50 to-white rounded-xl p-3 hover:from-indigo-50/40 hover:to-white border border-slate-100 hover:border-indigo-200 transition">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="text-sm font-semibold truncate group-hover:text-indigo-700 transition">
                                        {{ $t->tsr?->name ?? $t->name }}
                                    </div>
                                    <div class="text-xs text-slate-500 mt-0.5 truncate">
                                        {{ $t->workflow?->project?->client?->name ?? '—' }} · {{ $t->workflow?->project?->name ?? '—' }}
                                    </div>
                                </div>
                                <div class="flex flex-col items-end gap-1 shrink-0">
                                    <span class="text-[10px] uppercase tracking-wide px-2 py-0.5 rounded-full ring-1 {{ $chip }}">
                                        {{ str_replace('_',' ', $t->status) }}
                                    </span>
                                    @if($t->assignee)
                                        <span class="inline-flex items-center gap-1 text-[10px] text-slate-500">
                                            <span class="h-4 w-4 rounded-full bg-linear-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center text-[8px] font-semibold">{{ strtoupper(substr($t->assignee->name, 0, 1)) }}</span>
                                            {{ $t->assignee->name }}
                                        </span>
                                    @endif
                                </div>
                            </div>
                        </a>
                    </li>
                @empty
                    <li class="pl-10 py-8 text-sm text-slate-400 text-center">No activity yet.</li>
                @endforelse
            </ol>
        </div>
    </section>

    {{-- Workflow templates bento --}}
    @if($templates->count() > 0)
    <section class="mb-6">
        <div class="flex items-center justify-between mb-3">
            <div>
                <h3 class="text-sm font-semibold tracking-tight">Workflow templates</h3>
                <p class="text-[11px] text-slate-500 mt-0.5">Pre-built playbooks · apply to a project and the workflow self-starts.</p>
            </div>
            <a href="{{ route('templates.page') }}" class="text-xs text-indigo-600 hover:text-indigo-800 inline-flex items-center gap-0.5 group transition">
                Manage
                <svg class="h-3 w-3 transition-transform group-hover:translate-x-0.5" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
            </a>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
            @foreach($templates as $i => $tpl)
                @php
                    // Workflows no longer carry a fixed tier — pick a palette
                    // deterministically by template id so each card stays
                    // visually distinct.
                    $palettes = [
                        ['from-sky-400 via-indigo-500 to-violet-500',   'glow-indigo'],
                        ['from-amber-400 via-orange-500 to-rose-500',   'glow-rose'],
                        ['from-yellow-300 via-amber-400 to-orange-500', 'glow-emerald'],
                        ['from-emerald-400 via-teal-500 to-cyan-500',   'glow-emerald'],
                        ['from-rose-400 via-pink-500 to-fuchsia-500',   'glow-violet'],
                        ['from-slate-300 to-slate-500',                 'glow-violet'],
                    ];
                    [$tone, $glow] = $palettes[$tpl->id % count($palettes)];
                @endphp
                <a href="{{ route('templates.page') }}"
                   class="lift-in lift-in-{{ ($i % 5) + 1 }} bento spotlight group relative overflow-hidden block p-5"
                   @mousemove="$el.style.setProperty('--mx', ($event.offsetX) + 'px'); $el.style.setProperty('--my', ($event.offsetY) + 'px')"
                   x-data>
                    {{-- Top accent rail --}}
                    <div class="absolute inset-x-0 top-0 h-1 bg-linear-to-r {{ $tone }}"></div>
                    <div class="flex items-start justify-between gap-3 mb-2 pt-1">
                        <div>
                            <div class="text-base font-semibold tracking-tight group-hover:text-indigo-700 transition">{{ $tpl->name }}</div>
                            <div class="text-[10px] uppercase tracking-[0.22em] text-slate-400 mt-1">workflow</div>
                        </div>
                        <div class="h-10 w-10 rounded-2xl bg-linear-to-br {{ $tone }} flex items-center justify-center text-white {{ $glow }}">
                            <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 20 20"><path d="M9.05 1.243a1 1 0 011.9 0l1.658 5.103h5.367a1 1 0 01.588 1.81l-4.343 3.155 1.66 5.103a1 1 0 01-1.539 1.118L10 14.347l-4.34 3.185a1 1 0 01-1.54-1.118l1.66-5.103L1.437 8.156a1 1 0 01.588-1.81H7.39L9.05 1.243z"/></svg>
                        </div>
                    </div>
                    <p class="text-xs text-slate-500 leading-relaxed line-clamp-2 min-h-[2.4rem]">{{ $tpl->description ?? 'No description.' }}</p>
                    <div class="mt-4 flex items-center justify-between text-[10px] uppercase tracking-[0.18em] text-slate-500">
                        <span class="tabular-nums"><strong class="text-slate-700">{{ $tpl->tasks_count }}</strong> tasks</span>
                        <span class="tabular-nums"><strong class="text-slate-700">{{ $tpl->workflows_count }}</strong> in use</span>
                    </div>
                    <div class="absolute -bottom-14 -right-14 h-36 w-36 rounded-full bg-linear-to-br {{ $tone }} opacity-15 blur-3xl group-hover:opacity-30 transition"></div>
                </a>
            @endforeach
        </div>
    </section>
    @endif

</x-layout>
