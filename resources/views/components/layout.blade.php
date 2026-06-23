@props(['heading' => 'Dashboard', 'subheading' => null, 'title' => null])
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? ($heading . ' · SkyD') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body
    x-data="{
        drawer: false,
        collapsed: localStorage.getItem('skyd_collapsed') === '1',
        toggleCollapsed() { this.collapsed = !this.collapsed; localStorage.setItem('skyd_collapsed', this.collapsed ? '1' : '0'); }
    }"
    class="h-full font-sans text-slate-800 antialiased">

@php
    $isReviewer = auth()->user()?->hasRole('admin', 'pm');
    $pendingApprovals = $isReviewer
        ? \App\Models\TaskCaseRequest::where('status', 'pending')->count()
        : 0;

    $me = auth()->user();
    $isAdmin = $me?->hasRole('admin') ?? false;

    // Admins manage; they don't own a personal queue. Their nav swaps in a
    // "Team queue" entry pointing at the same sheet route — which now
    // defaults to an "all employees" aggregate view for admins.
    $queueItem = $isAdmin
        ? ['label' => 'Team queue', 'route' => 'sheet', 'icon' => 'M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-3a4 4 0 110-8 4 4 0 010 8zm7-2a3 3 0 11-6 0 3 3 0 016 0z']
        : ['label' => 'My Queue',   'route' => 'sheet', 'icon' => 'M9 5h6a2 2 0 012 2v12a2 2 0 01-2 2H9a2 2 0 01-2-2V7a2 2 0 012-2zM9 9h6M9 13h6M9 17h4'];

    $nav = [
        ['label' => 'Dashboard',  'route' => 'dashboard',     'icon' => 'M3 12l9-9 9 9M5 10v10h4v-6h6v6h4V10'],
        ['label' => 'CRM',        'route' => 'crm',           'icon' => 'M4 7h16M4 12h16M4 17h10'],
        $queueItem,
        ['label' => 'Projects',   'route' => 'projects.page', 'icon' => 'M3 7a2 2 0 012-2h4l2 3h8a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V7z'],
        ['label' => 'Templates',  'route' => 'templates.page','icon' => 'M5 4h14a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1V5a1 1 0 011-1zM5 14h14a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1v-4a1 1 0 011-1z'],
        ['label' => 'Clients',    'route' => 'clients.page',  'icon' => 'M16 11a4 4 0 10-8 0 4 4 0 008 0zM4 21a8 8 0 0116 0'],
        ['label' => 'TSR',        'route' => 'tsr.page',      'icon' => 'M9 12h6M9 16h6M9 8h6M5 4h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V6a2 2 0 012-2z'],
        ['label' => 'Extras',     'route' => 'extras.page',   'icon' => 'M12 4v16m-8-8h16'],
    ];

    // Approvals nav removed 2026-06-07: engineers no longer file edit/redesign
    // requests — admin/PM apply the case change directly for the employee.

    // Reports surface cross-employee KPI/delay data — visible to admin/PM
    // who run delivery, and business developer who needs the sales/client
    // angle. Engineers/freelancers/accountant don't see peer numbers.
    if ($me?->hasRole('admin', 'pm', 'business developer')) {
        $nav[] = [
            'label' => 'Reports',
            'route' => 'reports.page',
            'icon'  => 'M3 3v18h18M7 14l3-3 4 4 5-6',
        ];
    }

    // Reworks — audit of edited/redesigned tasks. Admin/PM only (same
    // reviewers who approve the case-change requests that spawn them).
    if ($me?->hasRole('admin', 'pm')) {
        $nav[] = [
            'label' => 'Reworks',
            'route' => 'reworks.page',
            'icon'  => 'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15',
        ];
    }

    // Coordination — cross-project follow-up board (open task + next task per
    // project, send flag, reminder cycle). Admin/PM only, like Reworks.
    if ($me?->hasRole('admin', 'pm')) {
        $nav[] = [
            'label' => 'Coordination',
            'route' => 'coordination.page',
            'icon'  => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z',
        ];
    }

    // Payment ledger — accountant's workspace; admin/PM see it for
    // oversight (read-only — they can't add or modify rows).
    if ($me?->canViewPayments()) {
        $nav[] = [
            'label' => 'Payments',
            'route' => 'payments.page',
            'icon'  => 'M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
        ];
    }

    if (auth()->user()?->hasRole('admin')) {
        $nav[] = [
            'label' => 'Employees',
            'route' => 'employees.page',
            'icon'  => 'M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-3a4 4 0 110-8 4 4 0 010 8zm7-2a3 3 0 11-6 0 3 3 0 016 0z',
        ];
        $nav[] = [
            'label' => 'Holidays',
            'route' => 'holidays.page',
            'icon'  => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
        ];
        $nav[] = [
            'label' => 'Rules',
            'route' => 'rules.page',
            'icon'  => 'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065zM15 12a3 3 0 11-6 0 3 3 0 016 0z',
        ];
    }

    $mobileNav = array_slice($nav, 0, 5);
@endphp

{{-- ============ Desktop / tablet sidebar ============ --}}
<aside
    :class="collapsed ? 'lg:w-20' : 'lg:w-64'"
    class="hidden lg:flex lg:fixed lg:inset-y-0 lg:left-0 lg:flex-col z-30
           bg-gradient-to-b from-slate-950 via-slate-900 to-slate-950 text-slate-100
           border-r border-slate-800/60 transition-[width] duration-300 ease-out">

    {{-- Logo area --}}
    <div class="h-16 flex items-center px-4 border-b border-slate-800/60">
        <button @click="toggleCollapsed()"
                class="flex items-center gap-2.5 w-full hover:opacity-90 transition">
            
            <div x-show="!collapsed" x-cloak class="text-left leading-tight">
                <div class="text-base font-semibold tracking-tight">SkyD</div>
                <div class="text-[10px] uppercase tracking-widest text-slate-400">Project Console</div>
            </div>
        </button>
    </div>

    {{-- Nav --}}
    <nav class="flex-1 overflow-y-auto dark-scroll py-4 px-3 space-y-1">
        @foreach($nav as $item)
            @php $active = request()->routeIs($item['route']); $badge = $item['badge'] ?? 0; @endphp
            <a href="{{ route($item['route']) }}"
               :title="collapsed ? '{{ $item['label'] }}' : null"
               class="relative group flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all
                      {{ $active
                            ? 'nav-active bg-white/5 text-white shadow-inner'
                            : 'text-slate-400 hover:text-white hover:bg-white/5' }}">
                <svg class="h-5 w-5 shrink-0 transition-transform group-hover:scale-110"
                     fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="{{ $item['icon'] }}"/>
                </svg>
                <span x-show="!collapsed" x-cloak class="text-sm font-medium flex-1">{{ $item['label'] }}</span>
                @if($badge > 0)
                    <span x-show="!collapsed" x-cloak
                          class="ml-auto text-[10px] font-semibold bg-rose-500 text-white rounded-full min-w-[18px] h-[18px] px-1 flex items-center justify-center">{{ $badge > 9 ? '9+' : $badge }}</span>
                    <span x-show="collapsed"
                          class="absolute top-1 right-1 h-2 w-2 rounded-full bg-rose-500"></span>
                @endif
            </a>
        @endforeach
    </nav>

    {{-- Footer --}}
    <div class="border-t border-slate-800/60 p-3">
        @auth
            <div class="flex items-center gap-2 px-2 py-2 rounded-xl hover:bg-white/5 transition">
                <div class="h-9 w-9 shrink-0 rounded-full bg-gradient-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center text-sm font-semibold ring-2 ring-slate-900">
                    {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                </div>
                <div x-show="!collapsed" x-cloak class="flex-1 min-w-0 leading-tight">
                    <div class="text-sm font-medium truncate">{{ auth()->user()->name }}</div>
                    <div class="text-[10px] uppercase tracking-wide text-slate-400">{{ auth()->user()->role }}</div>
                </div>
                <form x-show="!collapsed" x-cloak method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="text-slate-400 hover:text-rose-400 p-1.5" title="Sign out">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h6a2 2 0 012 2v1"/>
                        </svg>
                    </button>
                </form>
            </div>
        @endauth
    </div>
</aside>

{{-- ============ Mobile / tablet drawer ============ --}}
<div x-show="drawer" x-cloak
     x-transition.opacity
     @click="drawer = false"
     class="lg:hidden fixed inset-0 bg-slate-950/60 backdrop-blur-sm z-40"></div>

<aside x-show="drawer" x-cloak
       x-transition:enter="transition transform ease-out duration-300"
       x-transition:enter-start="-translate-x-full"
       x-transition:enter-end="translate-x-0"
       x-transition:leave="transition transform ease-in duration-200"
       x-transition:leave-start="translate-x-0"
       x-transition:leave-end="-translate-x-full"
       class="lg:hidden fixed inset-y-0 left-0 w-72 bg-gradient-to-b from-slate-950 to-slate-900 text-slate-100 z-50 flex flex-col">
    <div class="h-16 flex items-center justify-between px-5 border-b border-slate-800/60">
        <div class="flex items-center gap-2.5">
            <div class="h-9 w-9 rounded-xl bg-gradient-to-br from-indigo-400 via-violet-500 to-fuchsia-500 flex items-center justify-center font-bold">S</div>
            <span class="font-semibold tracking-tight">SkyD</span>
        </div>
        <button @click="drawer = false" class="text-slate-400 hover:text-white p-1">
            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
    </div>
    <nav class="flex-1 overflow-y-auto dark-scroll p-3 space-y-1">
        @foreach($nav as $item)
            @php $active = request()->routeIs($item['route']); $badge = $item['badge'] ?? 0; @endphp
            <a href="{{ route($item['route']) }}"
               class="relative flex items-center gap-3 px-3 py-3 rounded-xl
                      {{ $active ? 'nav-active bg-white/5 text-white' : 'text-slate-300 hover:bg-white/5 hover:text-white' }}">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="{{ $item['icon'] }}"/>
                </svg>
                <span class="text-sm font-medium flex-1">{{ $item['label'] }}</span>
                @if($badge > 0)
                    <span class="text-[10px] font-semibold bg-rose-500 text-white rounded-full min-w-[18px] h-[18px] px-1 flex items-center justify-center">{{ $badge > 9 ? '9+' : $badge }}</span>
                @endif
            </a>
        @endforeach
    </nav>
    @auth
    <div class="border-t border-slate-800/60 p-4">
        <div class="flex items-center gap-3">
            <div class="h-10 w-10 rounded-full bg-gradient-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center font-semibold">
                {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
            </div>
            <div class="flex-1 min-w-0">
                <div class="text-sm font-medium truncate">{{ auth()->user()->name }}</div>
                <div class="text-[10px] uppercase text-slate-400">{{ auth()->user()->role }}</div>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="text-slate-400 hover:text-rose-400 text-xs">Sign out</button>
            </form>
        </div>
    </div>
    @endauth
</aside>

{{-- ============ Main column ============ --}}
<div :class="collapsed ? 'lg:pl-20' : 'lg:pl-64'" class="min-h-full flex flex-col transition-[padding] duration-300">

    {{-- Top bar --}}
    <header class="sticky top-0 z-20 bg-white/70 glass border-b border-slate-200">
        <div class="h-16 flex items-center justify-between gap-3 px-4 sm:px-6">
            <div class="flex items-center gap-3 min-w-0">
                <button @click="drawer = true" class="lg:hidden p-2 -ml-2 text-slate-600 hover:text-slate-900">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
                <div class="min-w-0">
                    <h1 class="text-lg sm:text-xl font-semibold tracking-tight truncate">{{ $heading }}</h1>
                    @isset($subheading)
                        <p class="text-xs text-slate-500 truncate">{{ $subheading }}</p>
                    @endisset
                </div>
            </div>

            <div class="flex items-center gap-2">
                {{-- Notification bell --}}
                @auth
                <div x-data="notificationBell()" x-init="start()" class="relative">
                    <button @click="toggle()"
                            class="relative p-2 rounded-xl hover:bg-slate-100 transition">
                        <svg class="h-5 w-5 text-slate-600" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                        <span x-show="count > 0" x-cloak
                              class="absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-rose-500 text-white text-[10px] font-semibold flex items-center justify-center ring-2 ring-white"
                              x-text="count > 9 ? '9+' : count"></span>
                    </button>

                    {{-- Dropdown --}}
                    <div x-show="open" x-cloak
                         @click.outside="open = false"
                         x-transition:enter="transition ease-out duration-150"
                         x-transition:enter-start="opacity-0 -translate-y-2"
                         x-transition:enter-end="opacity-100 translate-y-0"
                         class="absolute right-0 mt-2 w-80 sm:w-96 max-h-[28rem] overflow-hidden bg-white rounded-2xl border border-slate-200 shadow-2xl z-40">

                        <div class="flex items-center justify-between px-4 py-3 border-b border-slate-100">
                            <h4 class="text-sm font-semibold">Notifications</h4>
                            <div class="flex items-center gap-3">
                                <button @click="markAllRead()" x-show="count > 0"
                                        class="text-xs text-indigo-600 hover:underline">Mark all read</button>
                                <button @click="clearRead()" x-show="read.length > 0"
                                        class="text-xs text-slate-500 hover:text-rose-600 hover:underline"
                                        title="Delete all read notifications">Clear read</button>
                            </div>
                        </div>

                        <div class="max-h-80 overflow-y-auto dark-scroll">
                            <template x-if="!loading && unread.length === 0 && read.length === 0">
                                <div class="py-12 text-center text-sm text-slate-400">
                                    <svg class="h-10 w-10 mx-auto mb-2 text-slate-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                                    You're all caught up.
                                </div>
                            </template>

                            <template x-for="n in unread" :key="n.id">
                                <div class="group block px-4 py-3 hover:bg-slate-50 border-b border-slate-50 last:border-0 relative">
                                    <span class="absolute left-2 top-5 h-2 w-2 rounded-full" :class="dotColor(n)"></span>
                                    <a :href="hrefFor(n)" @click="markRead(n.id)" class="block pl-4 pr-7">
                                        <div class="flex items-start gap-2">
                                            <span class="text-[9px] uppercase tracking-widest font-semibold px-1.5 py-0.5 rounded mt-0.5"
                                                  :class="badgeClass(n)" x-text="kindLabel(n)"></span>
                                            <div class="flex-1 min-w-0">
                                                <div class="text-sm font-medium truncate" x-text="titleFor(n)"></div>
                                                <div class="text-xs text-slate-600 mt-0.5 line-clamp-2" x-text="messageFor(n)"></div>
                                                <div class="text-[11px] text-slate-400 mt-1" x-text="subtitleFor(n) + ' · ' + ago(n.created_at)"></div>
                                            </div>
                                        </div>
                                    </a>
                                    <button @click.stop="destroy(n.id)"
                                            class="absolute right-2 top-3 p-1 rounded text-slate-300 hover:text-rose-600 hover:bg-rose-50 opacity-0 group-hover:opacity-100 transition"
                                            title="Delete">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>
                                </div>
                            </template>

                            <template x-if="read.length > 0">
                                <div class="px-4 py-2 text-[10px] uppercase tracking-widest text-slate-400 bg-slate-50">Earlier</div>
                            </template>
                            <template x-for="n in read" :key="n.id">
                                <div class="group block px-4 py-3 hover:bg-slate-50 border-b border-slate-50 last:border-0 text-slate-500 relative">
                                    <a :href="hrefFor(n)" class="block pr-7">
                                        <div class="flex items-start gap-2">
                                            <span class="text-[9px] uppercase tracking-widest font-semibold px-1.5 py-0.5 rounded mt-0.5 opacity-60"
                                                  :class="badgeClass(n)" x-text="kindLabel(n)"></span>
                                            <div class="flex-1 min-w-0">
                                                <div class="text-sm truncate" x-text="titleFor(n)"></div>
                                                <div class="text-xs text-slate-400 mt-0.5 line-clamp-2" x-text="messageFor(n)"></div>
                                                <div class="text-[11px] text-slate-400 mt-1" x-text="subtitleFor(n) + ' · ' + ago(n.created_at)"></div>
                                            </div>
                                        </div>
                                    </a>
                                    <button @click.stop="destroy(n.id)"
                                            class="absolute right-2 top-3 p-1 rounded text-slate-300 hover:text-rose-600 hover:bg-rose-50 opacity-0 group-hover:opacity-100 transition"
                                            title="Delete">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
                @endauth

                {{-- Live Muscat clock (24h) --}}
                <div
                    x-data="muscatClock()"
                    x-init="start()"
                    class="hidden md:flex items-center gap-2 text-xs text-slate-600 pl-3 pr-3.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200/70 transition">
                    <svg class="h-3.5 w-3.5 text-indigo-500" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 2m6-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span x-text="date" class="font-medium"></span>
                    <span class="text-slate-300">·</span>
                    <span x-text="time" class="font-semibold tabular-nums text-slate-900"></span>
                    <span class="text-[10px] uppercase tracking-widest text-slate-400 ml-1">Muscat</span>
                    <span class="hidden lg:inline text-[10px] text-slate-400 border-l border-slate-300 pl-2 ml-1">
                        work {{ str_pad(config('scheduling.workday_start_hour'), 2, '0', STR_PAD_LEFT) }}:00–{{ str_pad(config('scheduling.workday_end_hour'), 2, '0', STR_PAD_LEFT) }}:00
                    </span>
                </div>
                @auth
                    <div class="h-9 w-9 lg:hidden rounded-full bg-gradient-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center text-sm font-semibold">
                        {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                    </div>
                @endauth
            </div>
        </div>
    </header>

    {{-- Page content --}}
    <main class="flex-1 px-4 sm:px-6 py-5 sm:py-7 pb-24 lg:pb-7">
        {{ $slot }}
    </main>
</div>

{{-- ============ Mobile bottom nav ============ --}}
<nav class="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white/95 glass border-t border-slate-200">
    <div class="grid grid-cols-5 h-16">
        @foreach($mobileNav as $item)
            @php $active = request()->routeIs($item['route']); @endphp
            <a href="{{ route($item['route']) }}"
               class="relative flex flex-col items-center justify-center gap-0.5 text-[10px] font-medium transition
                      {{ $active ? 'text-indigo-600' : 'text-slate-500 active:text-slate-900' }}">
                @if($active)
                    <span class="absolute top-0 left-1/2 -translate-x-1/2 h-0.5 w-8 rounded-b-full bg-gradient-to-r from-indigo-500 to-violet-500"></span>
                @endif
                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="{{ $item['icon'] }}"/>
                </svg>
                <span>{{ $item['label'] }}</span>
            </a>
        @endforeach
    </div>
</nav>

<script>
    function notificationBell() {
        return {
            open: false,
            loading: true,
            count: 0,
            unread: [],
            read: [],
            csrf() { return document.querySelector('meta[name=csrf-token]').content; },
            async fetchAll() {
                try {
                    const r = await fetch('/notifications', { headers: { 'Accept': 'application/json' } });
                    if (!r.ok) return;
                    const data = await r.json();
                    this.count  = data.unread_count;
                    this.unread = data.unread;
                    this.read   = data.read;
                } finally { this.loading = false; }
            },
            async markRead(id) {
                await fetch(`/notifications/${id}/read`, { method: 'POST', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                this.fetchAll();
            },
            async markAllRead() {
                await fetch('/notifications/read-all', { method: 'POST', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                this.fetchAll();
            },
            async destroy(id) {
                // Optimistic: drop the row locally so the dropdown stays
                // responsive; backend delete is fire-and-forget. fetchAll
                // afterwards reconciles state if anything was missed.
                this.unread = this.unread.filter(n => n.id !== id);
                this.read   = this.read.filter(n => n.id !== id);
                await fetch(`/notifications/${id}`, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                this.fetchAll();
            },
            async clearRead() {
                await fetch('/notifications/clear-read', { method: 'DELETE', headers: { 'X-CSRF-TOKEN': this.csrf() } });
                this.fetchAll();
            },
            toggle() { this.open = !this.open; if (this.open) this.fetchAll(); },

            // === Kind-aware routing / labelling ===========================
            // Different notification kinds need to land you in different
            // parts of the app. The bell used to send everyone to
            // /projects-page/{id}, which 404'd for case_request_*  and
            // adhoc_assigned because they don't carry a project_id (or
            // the project doesn't matter — the engineer needs Approvals
            // or Extras, not the project detail).
            hrefFor(n) {
                const d   = n.data || {};
                const k   = d.kind || this.inferKind(n);
                if (k === 'case_request_created')   return '/approvals';
                if (k === 'case_request_decided')   return d.project_id ? `/projects-page/${d.project_id}` : '/sheet';
                if (k === 'adhoc_assigned')         return '/extras';
                if (k === 'payment_ready')          return '/payments-page';
                if (k === 'payment_unmatched')      return d.project_id ? `/projects-page/${d.project_id}` : '/payments-page';
                if (k === 'task_ready_to_close')   return d.project_id ? `/projects-page/${d.project_id}` : '/sheet';
                if (k === 'project_hold_expired')  return '/crm';
                if (k === 'coordination_cycle_due') return '/coordination';
                // Security pings (password reset by admin, user-delete
                // cleanup notice) land on the bell only — no action page
                // because there's nothing for the recipient to do beyond
                // reading the message.
                if (k === 'password_reset')        return '#';
                if (k === 'user_deleted')          return '#';
                if (d.is_subtask || k === 'subtask_assigned' || k === 'subtask_opened') {
                    return d.project_id ? `/projects-page/${d.project_id}` : '/sheet';
                }
                return d.project_id ? `/projects-page/${d.project_id}` : '/sheet';
            },
            // Old notification rows pre-date the `kind` field — infer from
            // the payload shape so users with stale rows still see useful
            // labels instead of "task".
            inferKind(n) {
                const d = n.data || {};
                if (d.request_id && d.status) return 'case_request_decided';
                if (d.request_id)             return 'case_request_created';
                if (d.is_adhoc)               return 'adhoc_assigned';
                if (d.is_subtask)             return 'subtask_opened';
                return 'task_opened';
            },
            kindLabel(n) {
                const k = (n.data && n.data.kind) || this.inferKind(n);
                return {
                    task_assigned:         'Assigned',
                    task_opened:           'Ready',
                    subtask_assigned:      'Assigned',
                    subtask_opened:        'Ready',
                    adhoc_assigned:        'Extra',
                    case_request_created:  'Review',
                    case_request_decided:  (n.data && n.data.status === 'approved') ? 'Approved' : 'Rejected',
                    payment_ready:         'Payment',
                    payment_unmatched:     'Payment',
                    task_ready_to_close:   'Ready',
                    project_hold_expired:  'Hold',
                    coordination_cycle_due:'Coord',
                    password_reset:        'Security',
                    user_deleted:          'Cleanup',
                }[k] || 'Note';
            },
            badgeClass(n) {
                const k = (n.data && n.data.kind) || this.inferKind(n);
                return {
                    task_assigned:         'bg-sky-100 text-sky-700',
                    task_opened:           'bg-emerald-100 text-emerald-700',
                    subtask_assigned:      'bg-sky-100 text-sky-700',
                    subtask_opened:        'bg-emerald-100 text-emerald-700',
                    adhoc_assigned:        'bg-amber-100 text-amber-700',
                    case_request_created:  'bg-violet-100 text-violet-700',
                    case_request_decided:  (n.data && n.data.status === 'approved') ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700',
                    payment_ready:         'bg-teal-100 text-teal-700',
                    payment_unmatched:     'bg-rose-100 text-rose-700',
                    task_ready_to_close:   'bg-violet-100 text-violet-700',
                    project_hold_expired:  'bg-amber-100 text-amber-700',
                    coordination_cycle_due:'bg-indigo-100 text-indigo-700',
                    password_reset:        'bg-rose-100 text-rose-700',
                    user_deleted:          'bg-slate-100 text-slate-700',
                }[k] || 'bg-slate-100 text-slate-600';
            },
            dotColor(n) {
                const k = (n.data && n.data.kind) || this.inferKind(n);
                return {
                    task_assigned:         'bg-sky-500',
                    task_opened:           'bg-emerald-500',
                    subtask_assigned:      'bg-sky-500',
                    subtask_opened:        'bg-emerald-500',
                    adhoc_assigned:        'bg-amber-500',
                    case_request_created:  'bg-violet-500',
                    case_request_decided:  (n.data && n.data.status === 'approved') ? 'bg-emerald-500' : 'bg-rose-500',
                    payment_ready:         'bg-teal-500',
                    payment_unmatched:     'bg-rose-500',
                    task_ready_to_close:   'bg-violet-500',
                    project_hold_expired:  'bg-amber-500',
                    coordination_cycle_due:'bg-indigo-500',
                    password_reset:        'bg-rose-500',
                    user_deleted:          'bg-slate-500',
                }[k] || 'bg-indigo-500';
            },
            titleFor(n) {
                const d = n.data || {};
                return d.task_name || d.project_name || 'Notification';
            },
            messageFor(n) {
                const d = n.data || {};
                return d.message || '';
            },
            subtitleFor(n) {
                const d = n.data || {};
                const parts = [];
                if (d.project_name) parts.push(d.project_name);
                if (d.client_name)  parts.push(d.client_name);
                if (d.parent_name)  parts.push('↳ ' + d.parent_name);
                return parts.join(' · ');
            },

            ago(iso) {
                const d = new Date(iso); const s = Math.floor((Date.now() - d.getTime()) / 1000);
                if (s < 60) return 'just now';
                if (s < 3600) return Math.floor(s/60) + 'm ago';
                if (s < 86400) return Math.floor(s/3600) + 'h ago';
                return Math.floor(s/86400) + 'd ago';
            },
            start() {
                this.fetchAll();
                setInterval(() => this.fetchAll(), 30000); // poll every 30s
            },
        };
    }

    function muscatClock() {
        const TZ = 'Asia/Muscat';
        const dateFmt = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, weekday: 'short', day: '2-digit', month: 'short' });
        const timeFmt = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
        return {
            date: '',
            time: '',
            tick() {
                const now = new Date();
                this.date = dateFmt.format(now);
                this.time = timeFmt.format(now);
            },
            start() {
                this.tick();
                setInterval(() => this.tick(), 1000);
            },
        };
    }

    // ===== Global toast system =====
    // Replaces native window.alert() with non-blocking, type-coloured pop-ups
    // that stack bottom-right and auto-dismiss. Every blade file calls this
    // via window.toast(message, type) — keep the API stable so we don't have
    // to revisit every fetch handler if we restyle.
    //   toast(msg)              → info (slate)    · 3.5s
    //   toast(msg, 'success')   → emerald         · 3.5s
    //   toast(msg, 'error')     → rose            · 5.5s (longer so errors are readable)
    (function () {
        const styles = {
            error:   { box: 'bg-rose-50 border-rose-200 text-rose-800',         icon: '⚠' },
            success: { box: 'bg-emerald-50 border-emerald-200 text-emerald-800',icon: '✓' },
            info:    { box: 'bg-white border-slate-200 text-slate-800',         icon: 'ℹ' },
        };
        let container;
        function ensureContainer() {
            if (container && document.body.contains(container)) return container;
            container = document.createElement('div');
            container.id = 'toast-container';
            container.className = 'fixed bottom-6 right-6 z-[60] flex flex-col gap-2 max-w-sm pointer-events-none';
            document.body.appendChild(container);
            return container;
        }
        function escapeHtml(s) {
            const d = document.createElement('div');
            d.textContent = String(s ?? '');
            return d.innerHTML;
        }
        window.toast = function (message, type) {
            type = type || 'info';
            const s = styles[type] || styles.info;
            const el = document.createElement('div');
            el.className = `pointer-events-auto px-4 py-3 rounded-xl border shadow-lg text-sm transition-all duration-200 opacity-0 translate-x-4 ${s.box}`;
            el.innerHTML = `
                <div class="flex items-start gap-2.5">
                    <span class="text-base leading-5 select-none" aria-hidden="true">${s.icon}</span>
                    <span class="flex-1 leading-snug">${escapeHtml(message)}</span>
                    <button type="button" class="text-slate-400 hover:text-slate-700 -mt-0.5 -mr-1 text-lg leading-none" aria-label="Dismiss">×</button>
                </div>`;
            ensureContainer().appendChild(el);
            const close = () => {
                el.classList.add('opacity-0', 'translate-x-4');
                setTimeout(() => el.remove(), 220);
            };
            el.querySelector('button').addEventListener('click', close);
            requestAnimationFrame(() => el.classList.remove('opacity-0', 'translate-x-4'));
            setTimeout(close, type === 'error' ? 5500 : 3500);
        };
    })();

    // ===== Global confirm dialog =====
    // Promise-based replacement for native confirm(): a non-blocking, styled,
    // keyboard-accessible modal (Esc cancels · Enter confirms · Tab traps).
    // Every blade calls window.confirmAction(opts) and awaits a boolean —
    // keep the API stable so we don't have to revisit every handler on a
    // restyle. Destructive by default (rose); pass danger:false for neutral.
    //   await confirmAction('Delete this?')                         → true/false
    //   await confirmAction({ title, message, confirmText,
    //                         cancelText, danger })                 → true/false
    (function () {
        function escapeHtml(s) {
            const d = document.createElement('div');
            d.textContent = String(s ?? '');
            return d.innerHTML;
        }
        window.confirmAction = function (opts) {
            if (typeof opts === 'string') opts = { message: opts };
            opts = opts || {};
            const title       = opts.title       ?? 'Are you sure?';
            const message     = opts.message     ?? '';
            const confirmText = opts.confirmText ?? 'Confirm';
            const cancelText  = opts.cancelText  ?? 'Cancel';
            const danger      = opts.danger !== false; // destructive unless told otherwise

            const confirmBtn = danger
                ? 'bg-rose-600 hover:bg-rose-700 focus:ring-rose-400'
                : 'bg-indigo-600 hover:bg-indigo-700 focus:ring-indigo-400';

            return new Promise((resolve) => {
                const prevFocus = document.activeElement;
                const overlay = document.createElement('div');
                overlay.className = 'fixed inset-0 z-[80] flex items-center justify-center p-4 bg-slate-900/40 backdrop-blur-sm opacity-0 transition-opacity duration-150';
                overlay.setAttribute('role', 'dialog');
                overlay.setAttribute('aria-modal', 'true');
                overlay.innerHTML = `
                    <div data-dialog class="w-full max-w-sm bg-white rounded-2xl shadow-xl ring-1 ring-slate-200 p-5 scale-95 transition-transform duration-150">
                        <h2 class="text-base font-semibold text-slate-900">${escapeHtml(title)}</h2>
                        ${message ? `<p class="mt-1.5 text-sm leading-snug text-slate-600">${escapeHtml(message)}</p>` : ''}
                        <div class="mt-5 flex justify-end gap-2.5">
                            <button type="button" data-cancel class="px-3.5 py-1.5 text-sm font-medium rounded-lg text-slate-700 bg-slate-100 hover:bg-slate-200 focus:outline-none focus:ring-2 focus:ring-slate-300 transition">${escapeHtml(cancelText)}</button>
                            <button type="button" data-confirm class="px-3.5 py-1.5 text-sm font-semibold rounded-lg text-white ${confirmBtn} focus:outline-none focus:ring-2 transition">${escapeHtml(confirmText)}</button>
                        </div>
                    </div>`;
                document.body.appendChild(overlay);

                const dialog     = overlay.querySelector('[data-dialog]');
                const btnConfirm = overlay.querySelector('[data-confirm]');
                const btnCancel  = overlay.querySelector('[data-cancel]');

                let done = false;
                const close = (result) => {
                    if (done) return;
                    done = true;
                    document.removeEventListener('keydown', onKey, true);
                    overlay.classList.add('opacity-0');
                    dialog.classList.add('scale-95');
                    setTimeout(() => {
                        overlay.remove();
                        if (prevFocus && typeof prevFocus.focus === 'function') prevFocus.focus();
                    }, 160);
                    resolve(result);
                };
                const onKey = (e) => {
                    if (e.key === 'Escape') { e.preventDefault(); close(false); }
                    else if (e.key === 'Enter') { e.preventDefault(); close(true); }
                    else if (e.key === 'Tab') {
                        // Trap focus between the two buttons.
                        const order = [btnCancel, btnConfirm];
                        const idx = order.indexOf(document.activeElement);
                        e.preventDefault();
                        order[e.shiftKey ? (idx <= 0 ? order.length - 1 : idx - 1)
                                         : (idx === order.length - 1 ? 0 : idx + 1)].focus();
                    }
                };

                btnConfirm.addEventListener('click', () => close(true));
                btnCancel.addEventListener('click', () => close(false));
                overlay.addEventListener('mousedown', (e) => { if (e.target === overlay) close(false); });
                document.addEventListener('keydown', onKey, true);

                requestAnimationFrame(() => {
                    overlay.classList.remove('opacity-0');
                    dialog.classList.remove('scale-95');
                    btnConfirm.focus();
                });
            });
        };
    })();
</script>
</body>
</html>
