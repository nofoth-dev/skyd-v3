@php
    use Carbon\CarbonImmutable;

    abort_unless(auth()->user()?->hasRole('admin', 'pm'), 403, 'Only admins and PMs can view the calendar.');

    // Compact projections for Alpine. Both holidays and leaves are stored as
    // one row per calendar day, so the front-end just needs a lookup by ISO
    // date to paint the month grid.
    $holidayRows = $holidays->map(fn ($h) => [
        'id'         => $h->id,
        'date'       => $h->date->format('Y-m-d'),
        'name'       => $h->name,
        'weekday'    => $h->date->format('l'),
        'pretty'     => $h->date->format('d M Y'),
        'year'       => (int) $h->date->format('Y'),
        'created_by' => $h->createdBy?->name,
        'is_past'    => $h->date->isPast(),
    ])->values();

    $leaveRows = $leaves->map(fn ($l) => [
        'id'         => $l->id,
        'user_id'    => (int) $l->user_id,
        'user_name'  => $l->user?->name ?? '—',
        'date'       => $l->date->format('Y-m-d'),
        'reason'     => $l->reason,
        'weekday'    => $l->date->format('l'),
        'pretty'     => $l->date->format('d M Y'),
        'year'       => (int) $l->date->format('Y'),
        'created_by' => $l->createdBy?->name,
        'is_past'    => $l->date->isPast(),
    ])->values();

    $employeeRows = $employees->map(fn ($u) => [
        'id'   => $u->id,
        'name' => $u->name,
        'role' => $u->role,
    ])->values();

    $today          = CarbonImmutable::now();
    $upcomingNext   = $holidays->filter(fn ($h) => $h->date->isFuture() || $h->date->isToday())->sortBy('date')->first();
    $thisYearCount  = $holidays->filter(fn ($h) => $h->date->format('Y') === $today->format('Y'))->count();
    $upcomingLeaves = $leaves->filter(fn ($l) => $l->date->isFuture() || $l->date->isToday())->count();

    // Omani week: Friday=5, Saturday=6 are weekend. Calendar headers start
    // from Sunday so weekends sit at the right edge (matches the firm's
    // mental model + the scheduling config).
    $dayLabels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
@endphp

<x-layout heading="Calendar" subheading="Firm holidays + employee leaves · scheduler skips these dates">

    {{-- ============ Page hero ============ --}}
    <x-page-hero
        eyebrow="Admin / PM · Calendar"
        title='Off-days the firm and its <span class="text-gradient">people</span> take.'
        subtitle="One calendar for everything that pauses the scheduler — Eid, National Day, annual leave, sick days. Click any date to add."
        tone="amber">
        <div class="rounded-2xl glass-strong px-4 py-3 text-right">
            <div class="text-[10px] uppercase tracking-[0.22em] text-amber-100/80">Next holiday</div>
            <div class="text-sm font-semibold text-white mt-0.5">
                @if($upcomingNext)
                    {{ $upcomingNext->name }}
                @else
                    <span class="text-slate-300">— none scheduled —</span>
                @endif
            </div>
            <div class="text-[10px] text-slate-300/80 tabular-nums mt-0.5">
                @if($upcomingNext)
                    {{ $upcomingNext->date->format('d M Y') }} ·
                    {{ $upcomingNext->date->diffForHumans() }}
                @else
                    Add one below
                @endif
            </div>
        </div>
    </x-page-hero>

    <div x-data="calendarPage({
            holidays: {{ Js::from($holidayRows) }},
            leaves: {{ Js::from($leaveRows) }},
            employees: {{ Js::from($employeeRows) }},
            canManageHolidays: {{ Js::from($canManageHolidays) }},
            canManageLeaves: {{ Js::from($canManageLeaves) }},
            today: '{{ $today->format('Y-m-d') }}',
         })"
         class="mt-5 space-y-5">

        {{-- ============ Stat strip ============ --}}
        <section class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
            <div class="lift-in lift-in-1 bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-4 sm:p-5 relative overflow-hidden">
                <div class="absolute -top-10 -right-10 h-24 w-24 rounded-full bg-gradient-to-br from-amber-200/50 to-orange-100/0 blur-2xl pointer-events-none"></div>
                <div class="h-10 w-10 rounded-2xl bg-gradient-to-br from-amber-500 to-orange-500 flex items-center justify-center shadow-lg shadow-amber-500/25">
                    <svg class="h-4.5 w-4.5 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                </div>
                <div class="mt-3 text-[10px] uppercase tracking-[0.22em] text-slate-500">Total holidays</div>
                <div class="mt-1 text-3xl font-semibold tabular-nums tracking-tight">{{ $holidays->count() }}</div>
            </div>
            <div class="lift-in lift-in-2 bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-4 sm:p-5 relative overflow-hidden">
                <div class="absolute -top-10 -right-10 h-24 w-24 rounded-full bg-gradient-to-br from-emerald-200/50 to-teal-100/0 blur-2xl pointer-events-none"></div>
                <div class="h-10 w-10 rounded-2xl bg-gradient-to-br from-emerald-500 to-teal-500 flex items-center justify-center shadow-lg shadow-emerald-500/25">
                    <svg class="h-4.5 w-4.5 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                </div>
                <div class="mt-3 text-[10px] uppercase tracking-[0.22em] text-slate-500">Holidays this year</div>
                <div class="mt-1 text-3xl font-semibold tabular-nums tracking-tight">{{ $thisYearCount }}</div>
                <div class="text-[10px] text-slate-400 mt-0.5">{{ $today->format('Y') }}</div>
            </div>
            <div class="lift-in lift-in-3 bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-4 sm:p-5 relative overflow-hidden">
                <div class="absolute -top-10 -right-10 h-24 w-24 rounded-full bg-gradient-to-br from-indigo-200/50 to-violet-100/0 blur-2xl pointer-events-none"></div>
                <div class="h-10 w-10 rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-500 flex items-center justify-center shadow-lg shadow-indigo-500/25">
                    <svg class="h-4.5 w-4.5 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-5.13a4 4 0 11-8 0 4 4 0 018 0zm6 3a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                </div>
                <div class="mt-3 text-[10px] uppercase tracking-[0.22em] text-slate-500">Employee leaves</div>
                <div class="mt-1 text-3xl font-semibold tabular-nums tracking-tight">{{ $leaves->count() }}</div>
                <div class="text-[10px] text-slate-400 mt-0.5">{{ $upcomingLeaves }} upcoming</div>
            </div>
            <div class="lift-in lift-in-4 bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm p-4 sm:p-5 relative overflow-hidden">
                <div class="absolute -top-10 -right-10 h-24 w-24 rounded-full bg-gradient-to-br from-slate-200/50 to-slate-100/0 blur-2xl pointer-events-none"></div>
                <div class="h-10 w-10 rounded-2xl bg-gradient-to-br from-slate-700 to-slate-900 flex items-center justify-center shadow-lg shadow-slate-700/25">
                    <svg class="h-4.5 w-4.5 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                </div>
                <div class="mt-3 text-[10px] uppercase tracking-[0.22em] text-slate-500">People with leaves</div>
                <div class="mt-1 text-3xl font-semibold tabular-nums tracking-tight">{{ $leaves->pluck('user_id')->unique()->count() }}</div>
                <div class="text-[10px] text-slate-400 mt-0.5">of {{ $employees->count() }} active</div>
            </div>
        </section>

        {{-- ============ Calendar ============ --}}
        <section class="lift-in lift-in-5 bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm overflow-hidden">
            {{-- Toolbar --}}
            <header class="p-4 sm:p-5 border-b border-slate-100 flex flex-wrap items-center gap-3 justify-between">
                <div class="flex items-center gap-2">
                    <button @click="prevMonth()"
                            class="h-9 w-9 rounded-xl ring-1 ring-slate-200 text-slate-600 hover:bg-slate-50 transition flex items-center justify-center"
                            title="Previous month">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                    </button>
                    <button @click="goToday()"
                            class="h-9 px-3 rounded-xl ring-1 ring-slate-200 text-xs font-medium text-slate-600 hover:bg-slate-50 transition">
                        Today
                    </button>
                    <button @click="nextMonth()"
                            class="h-9 w-9 rounded-xl ring-1 ring-slate-200 text-slate-600 hover:bg-slate-50 transition flex items-center justify-center"
                            title="Next month">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    </button>
                    <div class="ml-2 text-lg font-semibold tracking-tight" x-text="monthLabel()"></div>
                </div>

                <div class="flex items-center gap-2 flex-wrap">
                    {{-- Employee filter --}}
                    <div class="flex items-center gap-2">
                        <label class="text-[11px] uppercase tracking-[0.18em] text-slate-500">View</label>
                        <select x-model="filterUserId"
                                class="text-xs border-slate-300 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-amber-400 focus:border-amber-400 min-w-[160px]">
                            <option value="all">All employees</option>
                            <option value="none">Holidays only (no leaves)</option>
                            <template x-for="e in employees" :key="e.id">
                                <option :value="e.id" x-text="e.name"></option>
                            </template>
                        </select>
                    </div>

                    {{-- Add buttons --}}
                    @if($canManageHolidays)
                        <button @click="openAdd('holiday')"
                                class="text-xs font-semibold text-white bg-gradient-to-br from-amber-500 to-orange-500 hover:from-amber-600 hover:to-orange-600 rounded-lg px-3 py-2 shadow-md shadow-amber-500/25 transition active:scale-[0.98]">
                            + Holiday
                        </button>
                    @endif
                    @if($canManageLeaves)
                        <button @click="openAdd('leave')"
                                class="text-xs font-semibold text-white bg-gradient-to-br from-indigo-500 to-violet-500 hover:from-indigo-600 hover:to-violet-600 rounded-lg px-3 py-2 shadow-md shadow-indigo-500/25 transition active:scale-[0.98]">
                            + Leave
                        </button>
                    @endif
                </div>
            </header>

            {{-- Day-of-week header --}}
            <div class="grid grid-cols-7 border-b border-slate-100 bg-slate-50/60">
                @foreach($dayLabels as $i => $label)
                    <div class="px-2 py-2 text-[10px] uppercase tracking-[0.18em] text-center font-semibold
                                {{ in_array($i, [5, 6], true) ? 'text-amber-700' : 'text-slate-500' }}">
                        {{ $label }}
                    </div>
                @endforeach
            </div>

            {{-- Calendar grid --}}
            <div class="grid grid-cols-7 auto-rows-fr">
                <template x-for="cell in days()" :key="cell.iso">
                    <div class="border-r border-b border-slate-100 last:border-r-0 min-h-[110px] relative group transition"
                         :class="[
                            cell.inMonth ? 'bg-white' : 'bg-slate-50/40',
                            cell.isWeekend ? 'bg-amber-50/30' : '',
                            cell.isHoliday ? 'bg-amber-50' : '',
                            cell.isToday ? 'ring-2 ring-inset ring-emerald-400' : '',
                            (canManage()) ? 'cursor-pointer hover:bg-slate-50/80' : ''
                         ]"
                         @click="canManage() && openAdd(defaultTypeForRange(), cell.iso)">

                        {{-- Date number --}}
                        <div class="flex items-start justify-between px-2 pt-1.5">
                            <span class="text-[12px] font-semibold tabular-nums"
                                  :class="[
                                    cell.inMonth ? (cell.isWeekend ? 'text-amber-700' : 'text-slate-700') : 'text-slate-300',
                                    cell.isToday ? 'text-emerald-700' : ''
                                  ]"
                                  x-text="cell.day"></span>
                            <template x-if="cell.isToday">
                                <span class="text-[9px] uppercase tracking-wider text-emerald-700 bg-emerald-100 px-1.5 py-0.5 rounded">today</span>
                            </template>
                        </div>

                        {{-- Holiday chip --}}
                        <template x-if="cell.holiday">
                            <div class="mx-1.5 mt-1 px-1.5 py-0.5 rounded text-[10px] font-medium bg-amber-200/70 text-amber-900 truncate ring-1 ring-amber-300/60 flex items-center gap-1"
                                 :title="cell.holiday.name"
                                 @click.stop="removeHoliday(cell.holiday)">
                                <svg class="h-2.5 w-2.5 shrink-0" fill="currentColor" viewBox="0 0 8 8"><circle cx="4" cy="4" r="3"/></svg>
                                <span class="truncate" x-text="cell.holiday.name"></span>
                            </div>
                        </template>

                        {{-- Leave chips (up to 3, then "+N more") --}}
                        <div class="mt-1 space-y-0.5 px-1.5 pb-1.5">
                            <template x-for="(lv, idx) in cell.leaves.slice(0, 3)" :key="lv.id">
                                <div class="px-1.5 py-0.5 rounded text-[10px] truncate ring-1 flex items-center gap-1 cursor-pointer hover:opacity-90"
                                     :class="leaveChipClass(lv.user_id)"
                                     :title="lv.user_name + (lv.reason ? ' · ' + lv.reason : '')"
                                     @click.stop="removeLeave(lv)">
                                    <span class="h-1.5 w-1.5 rounded-full shrink-0" :class="leaveDotClass(lv.user_id)"></span>
                                    <span class="truncate" x-text="lv.user_name"></span>
                                </div>
                            </template>
                            <template x-if="cell.leaves.length > 3">
                                <div class="text-[10px] text-slate-500 px-1.5">+<span x-text="cell.leaves.length - 3"></span> more</div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>

            {{-- Legend --}}
            <footer class="px-4 sm:px-5 py-3 border-t border-slate-100 flex flex-wrap items-center gap-x-4 gap-y-2 text-[11px] text-slate-500">
                <span class="inline-flex items-center gap-1.5">
                    <span class="h-3 w-3 rounded bg-amber-200 ring-1 ring-amber-300"></span>
                    <span>Holiday</span>
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span class="h-3 w-3 rounded bg-amber-50 ring-1 ring-amber-200"></span>
                    <span>Weekend (Fri/Sat)</span>
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span class="h-3 w-3 rounded bg-indigo-200 ring-1 ring-indigo-300"></span>
                    <span>Employee leave</span>
                </span>
                <span class="inline-flex items-center gap-1.5">
                    <span class="h-3 w-3 rounded ring-2 ring-emerald-400"></span>
                    <span>Today</span>
                </span>
                @if($canManageHolidays || $canManageLeaves)
                    <span class="ml-auto text-slate-400 text-[10px]">Click any cell to add · click a chip to delete</span>
                @endif
            </footer>
        </section>

        {{-- ============ Holidays catalog (grouped by year) ============ --}}
        <section class="lift-in bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm overflow-hidden">
            <header class="flex items-end justify-between gap-3 p-5 sm:p-6 pb-4 border-b border-slate-100">
                <div class="flex items-start gap-3">
                    <div class="h-10 w-10 rounded-2xl bg-gradient-to-br from-amber-500 to-orange-500 flex items-center justify-center shadow-lg shadow-amber-500/25 shrink-0">
                        <svg class="h-4.5 w-4.5 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <div>
                        <h3 class="text-base font-semibold tracking-tight">Holiday catalog</h3>
                        <p class="text-xs text-slate-500">Firm-wide off-days. Past ones stay for historical accuracy.</p>
                    </div>
                </div>
                <span class="text-[11px] text-slate-400 tabular-nums px-2.5 py-1 rounded-full bg-slate-50 ring-1 ring-slate-100" x-text="holidays.length + ' holidays'"></span>
            </header>

            <template x-if="holidays.length === 0">
                <div class="px-6 py-12 text-center text-sm text-slate-500">
                    No holidays yet. Add one above.
                </div>
            </template>

            <div class="divide-y divide-slate-100">
                <template x-for="year in holidayYears()" :key="year">
                    <div>
                        <div class="px-5 sm:px-6 py-3 bg-slate-50/60 flex items-center justify-between">
                            <h4 class="text-[11px] uppercase tracking-[0.22em] text-slate-500 font-semibold" x-text="year"></h4>
                            <span class="text-[10px] text-slate-400 tabular-nums" x-text="holidaysByYear(year).length + ' days'"></span>
                        </div>
                        <ul class="divide-y divide-slate-100">
                            <template x-for="h in holidaysByYear(year)" :key="h.id">
                                <li class="px-5 sm:px-6 py-3 flex items-center gap-4 hover:bg-slate-50/60 transition"
                                    :class="h.is_past ? 'opacity-60' : ''">
                                    <div class="h-10 w-10 rounded-xl flex flex-col items-center justify-center shrink-0 shadow-sm"
                                         :class="h.is_past
                                            ? 'bg-slate-100 text-slate-400'
                                            : 'bg-gradient-to-br from-amber-100 to-orange-100 text-amber-700 ring-1 ring-amber-200'">
                                        <span class="text-[9px] uppercase tracking-wider font-semibold leading-none" x-text="monthShort(h.date)"></span>
                                        <span class="text-base font-bold tabular-nums leading-none mt-0.5" x-text="parseInt(h.date.slice(8, 10), 10)"></span>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="text-sm font-medium truncate" x-text="h.name"></div>
                                        <div class="text-[11px] text-slate-500 flex items-center gap-2 mt-0.5">
                                            <span x-text="h.weekday"></span>
                                            <span class="text-slate-300">·</span>
                                            <span class="tabular-nums" x-text="h.pretty"></span>
                                            <template x-if="h.created_by">
                                                <span class="text-slate-300">·</span>
                                            </template>
                                            <template x-if="h.created_by">
                                                <span class="text-[10px]">by <span x-text="h.created_by"></span></span>
                                            </template>
                                        </div>
                                    </div>
                                    @if($canManageHolidays)
                                        <button @click="removeHoliday(h)"
                                                class="text-slate-400 hover:text-rose-600 p-1.5 rounded-lg hover:bg-rose-50 transition"
                                                title="Delete">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                        </button>
                                    @endif
                                </li>
                            </template>
                        </ul>
                    </div>
                </template>
            </div>
        </section>

        {{-- ============ Leaves (grouped by employee) ============ --}}
        <section class="lift-in bg-white rounded-3xl ring-1 ring-slate-200 shadow-sm overflow-hidden">
            <header class="flex items-end justify-between gap-3 p-5 sm:p-6 pb-4 border-b border-slate-100">
                <div class="flex items-start gap-3">
                    <div class="h-10 w-10 rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-500 flex items-center justify-center shadow-lg shadow-indigo-500/25 shrink-0">
                        <svg class="h-4.5 w-4.5 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-5.13a4 4 0 11-8 0 4 4 0 018 0zm6 3a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    </div>
                    <div>
                        <h3 class="text-base font-semibold tracking-tight">Employee leaves</h3>
                        <p class="text-xs text-slate-500">Filter at the top applies here too. Click an employee to expand.</p>
                    </div>
                </div>
                <span class="text-[11px] text-slate-400 tabular-nums px-2.5 py-1 rounded-full bg-slate-50 ring-1 ring-slate-100"
                      x-text="filteredLeaves().length + ' day(s)'"></span>
            </header>

            <template x-if="filteredLeaves().length === 0">
                <div class="px-6 py-12 text-center text-sm text-slate-500">
                    No leaves recorded.
                    <template x-if="canManageLeaves">
                        <button @click="openAdd('leave')" class="text-indigo-600 hover:underline">Add one</button>
                    </template>
                </div>
            </template>

            <div class="divide-y divide-slate-100">
                <template x-for="group in leavesByEmployee()" :key="group.user_id">
                    <div>
                        <div class="px-5 sm:px-6 py-3 bg-slate-50/60 flex items-center justify-between">
                            <div class="flex items-center gap-2">
                                <span class="h-2 w-2 rounded-full" :class="leaveDotClass(group.user_id)"></span>
                                <h4 class="text-sm font-semibold text-slate-700" x-text="group.user_name"></h4>
                            </div>
                            <span class="text-[10px] text-slate-400 tabular-nums" x-text="group.items.length + ' days'"></span>
                        </div>
                        <ul class="divide-y divide-slate-100">
                            <template x-for="lv in group.items" :key="lv.id">
                                <li class="px-5 sm:px-6 py-2.5 flex items-center gap-4 hover:bg-slate-50/60 transition"
                                    :class="lv.is_past ? 'opacity-60' : ''">
                                    <div class="h-9 w-9 rounded-xl flex flex-col items-center justify-center shrink-0 shadow-sm"
                                         :class="lv.is_past
                                            ? 'bg-slate-100 text-slate-400'
                                            : 'bg-gradient-to-br from-indigo-100 to-violet-100 text-indigo-700 ring-1 ring-indigo-200'">
                                        <span class="text-[8px] uppercase tracking-wider font-semibold leading-none" x-text="monthShort(lv.date)"></span>
                                        <span class="text-sm font-bold tabular-nums leading-none mt-0.5" x-text="parseInt(lv.date.slice(8, 10), 10)"></span>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="text-[12px] flex items-center gap-2 flex-wrap">
                                            <span class="font-medium text-slate-700" x-text="lv.pretty"></span>
                                            <span class="text-slate-300">·</span>
                                            <span class="text-slate-500" x-text="lv.weekday"></span>
                                            <template x-if="lv.reason">
                                                <span class="text-[10px] px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-700 ring-1 ring-indigo-100"
                                                      x-text="lv.reason"></span>
                                            </template>
                                        </div>
                                        <template x-if="lv.created_by">
                                            <div class="text-[10px] text-slate-400 mt-0.5">by <span x-text="lv.created_by"></span></div>
                                        </template>
                                    </div>
                                    @if($canManageLeaves)
                                        <button @click="removeLeave(lv)"
                                                class="text-slate-400 hover:text-rose-600 p-1.5 rounded-lg hover:bg-rose-50 transition"
                                                title="Delete">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                        </button>
                                    @endif
                                </li>
                            </template>
                        </ul>
                    </div>
                </template>
            </div>
        </section>

        {{-- ============ Add modal (Holiday or Leave) ============ --}}
        <div x-show="addOpen" x-cloak
             class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/40 backdrop-blur-sm"
             @click.self="closeAdd()"
             x-transition.opacity>
            <div class="bg-white rounded-2xl shadow-2xl ring-1 ring-slate-200 w-full max-w-md overflow-hidden"
                 x-transition>
                <header class="px-5 py-4 border-b border-slate-100 flex items-center gap-3">
                    <div class="h-9 w-9 rounded-xl flex items-center justify-center shadow-sm"
                         :class="draft.type === 'holiday'
                            ? 'bg-gradient-to-br from-amber-500 to-orange-500 text-white shadow-amber-500/25'
                            : 'bg-gradient-to-br from-indigo-500 to-violet-500 text-white shadow-indigo-500/25'">
                        <svg x-show="draft.type === 'holiday'" class="h-4.5 w-4.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        <svg x-show="draft.type === 'leave'" class="h-4.5 w-4.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-5.13a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                    </div>
                    <div class="flex-1">
                        <h3 class="text-base font-semibold tracking-tight" x-text="draft.type === 'holiday' ? 'Add holiday' : 'Add employee leave'"></h3>
                        <p class="text-[11px] text-slate-500" x-text="draft.type === 'holiday' ? 'Firm-wide off-day · affects every queue' : 'Per-employee · affects only that engineer\'s queue'"></p>
                    </div>
                    <button @click="closeAdd()" class="text-slate-400 hover:text-slate-700 p-1.5 rounded-lg hover:bg-slate-100 transition">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </header>

                <div class="p-5 space-y-4">
                    {{-- Type toggle --}}
                    <template x-if="canManageHolidays && canManageLeaves">
                        <div class="flex rounded-xl ring-1 ring-slate-200 p-0.5 bg-slate-50">
                            <button @click="draft.type = 'holiday'"
                                    type="button"
                                    class="flex-1 text-xs font-semibold py-1.5 rounded-lg transition"
                                    :class="draft.type === 'holiday' ? 'bg-white text-amber-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'">
                                Holiday
                            </button>
                            <button @click="draft.type = 'leave'"
                                    type="button"
                                    class="flex-1 text-xs font-semibold py-1.5 rounded-lg transition"
                                    :class="draft.type === 'leave' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'">
                                Leave
                            </button>
                        </div>
                    </template>

                    {{-- Employee picker (leave only) --}}
                    <template x-if="draft.type === 'leave'">
                        <div>
                            <label class="block text-[11px] font-medium text-slate-600 mb-1">
                                Employee <span class="text-rose-500">*</span>
                            </label>
                            <select x-model="draft.user_id"
                                    class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-2 focus:ring-2 focus:ring-indigo-400 focus:border-indigo-400">
                                <option value="">— choose —</option>
                                <template x-for="e in employees" :key="e.id">
                                    <option :value="e.id" x-text="e.name + ' · ' + (e.role || '')"></option>
                                </template>
                            </select>
                        </div>
                    </template>

                    {{-- Name / reason --}}
                    <div>
                        <label class="block text-[11px] font-medium text-slate-600 mb-1">
                            <span x-text="draft.type === 'holiday' ? 'Holiday name' : 'Reason'"></span>
                            <span x-show="draft.type === 'holiday'" class="text-rose-500">*</span>
                            <span x-show="draft.type === 'leave'" class="text-slate-400 text-[10px]">(optional)</span>
                        </label>
                        <input x-model="draft.name"
                               :placeholder="draft.type === 'holiday' ? 'e.g. Eid Al-Fitr · Day 1' : 'e.g. Annual leave'"
                               class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-2 focus:ring-2 focus:ring-amber-400 focus:border-amber-400">
                    </div>

                    {{-- Date range --}}
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-[11px] font-medium text-slate-600 mb-1">From <span class="text-rose-500">*</span></label>
                            <input type="date" x-model="draft.date_from"
                                   class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-2 focus:ring-2 focus:ring-amber-400 focus:border-amber-400">
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-600 mb-1">To</label>
                            <input type="date" x-model="draft.date_to" :min="draft.date_from"
                                   class="w-full text-xs border-slate-300 rounded-lg px-2.5 py-2 focus:ring-2 focus:ring-amber-400 focus:border-amber-400">
                            <p class="text-[10px] text-slate-400 mt-1">Leave blank for a single day.</p>
                        </div>
                    </div>

                    {{-- Error --}}
                    <div x-show="error" x-text="error" x-cloak
                         class="text-xs text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2"></div>
                </div>

                <footer class="px-5 py-4 border-t border-slate-100 flex items-center justify-end gap-2">
                    <button @click="closeAdd()"
                            type="button"
                            class="text-xs font-medium text-slate-600 hover:bg-slate-50 rounded-lg px-3 py-2 transition">
                        Cancel
                    </button>
                    <button @click="submit()"
                            :disabled="!canSubmit() || busy"
                            class="text-xs font-semibold text-white rounded-lg px-3 py-2 shadow-md transition active:scale-[0.98] disabled:opacity-50"
                            :class="draft.type === 'holiday'
                                ? 'bg-gradient-to-br from-amber-500 to-orange-500 hover:from-amber-600 hover:to-orange-600 shadow-amber-500/25'
                                : 'bg-gradient-to-br from-indigo-500 to-violet-500 hover:from-indigo-600 hover:to-violet-600 shadow-indigo-500/25'">
                        <span x-show="!busy">Save</span>
                        <span x-show="busy" x-cloak>Saving…</span>
                    </button>
                </footer>
            </div>
        </div>
    </div>

    <script>
    function calendarPage(initial) {
        // Stable color palette indexed by user_id % N. We want the same engineer
        // to always have the same chip color regardless of which month the user
        // is viewing — easy at-a-glance recognition across months.
        const LEAVE_PALETTE = [
            { chip: 'bg-indigo-100 text-indigo-800 ring-indigo-200',  dot: 'bg-indigo-500'  },
            { chip: 'bg-emerald-100 text-emerald-800 ring-emerald-200', dot: 'bg-emerald-500' },
            { chip: 'bg-sky-100 text-sky-800 ring-sky-200',           dot: 'bg-sky-500'     },
            { chip: 'bg-rose-100 text-rose-800 ring-rose-200',        dot: 'bg-rose-500'    },
            { chip: 'bg-violet-100 text-violet-800 ring-violet-200',  dot: 'bg-violet-500'  },
            { chip: 'bg-teal-100 text-teal-800 ring-teal-200',        dot: 'bg-teal-500'    },
            { chip: 'bg-fuchsia-100 text-fuchsia-800 ring-fuchsia-200', dot: 'bg-fuchsia-500' },
            { chip: 'bg-orange-100 text-orange-800 ring-orange-200',  dot: 'bg-orange-500'  },
        ];
        const MONTHS_SHORT = ['JAN','FEB','MAR','APR','MAY','JUN','JUL','AUG','SEP','OCT','NOV','DEC'];
        const MONTHS_LONG  = ['January','February','March','April','May','June','July','August','September','October','November','December'];

        return {
            holidays:          initial.holidays,
            leaves:            initial.leaves,
            employees:         initial.employees,
            canManageHolidays: initial.canManageHolidays,
            canManageLeaves:   initial.canManageLeaves,
            todayIso:          initial.today,

            // Calendar cursor (year + 0-based month).
            cursor: (() => {
                const t = new Date(initial.today + 'T00:00:00');
                return { year: t.getFullYear(), month: t.getMonth() };
            })(),

            // Filter: 'all' | 'none' | user_id
            filterUserId: 'all',

            // Add modal state
            addOpen: false,
            draft: { type: 'holiday', name: '', user_id: '', date_from: '', date_to: '' },
            busy: false,
            error: '',

            csrf() { return document.querySelector('meta[name=csrf-token]').content; },

            canManage() { return this.canManageHolidays || this.canManageLeaves; },
            defaultTypeForRange() {
                // Default the modal to whichever the user can do; prefer leave
                // since holidays are rarer and admins still get the toggle.
                if (this.canManageLeaves) return 'leave';
                return 'holiday';
            },

            monthShort(iso) { return MONTHS_SHORT[parseInt(iso.slice(5, 7), 10) - 1]; },
            monthLabel() { return MONTHS_LONG[this.cursor.month] + ' ' + this.cursor.year; },

            prevMonth() {
                let { year, month } = this.cursor;
                month--;
                if (month < 0) { month = 11; year--; }
                this.cursor = { year, month };
            },
            nextMonth() {
                let { year, month } = this.cursor;
                month++;
                if (month > 11) { month = 0; year++; }
                this.cursor = { year, month };
            },
            goToday() {
                const t = new Date(this.todayIso + 'T00:00:00');
                this.cursor = { year: t.getFullYear(), month: t.getMonth() };
            },

            // Indexes for the calendar grid. Built fresh on each render —
            // small enough (a few hundred leaves max) that re-filtering is
            // cheaper than maintaining a Map.
            visibleLeavesByDate() {
                const out = {};
                let pool = this.leaves;
                if (this.filterUserId === 'none') return out;
                if (this.filterUserId !== 'all') {
                    const uid = parseInt(this.filterUserId, 10);
                    pool = pool.filter(l => l.user_id === uid);
                }
                for (const l of pool) {
                    (out[l.date] ||= []).push(l);
                }
                return out;
            },
            holidayByDate() {
                const out = {};
                for (const h of this.holidays) out[h.date] = h;
                return out;
            },

            // Build the 6×7 grid for the current month. We always render six
            // rows so the layout doesn't reflow as months change — same as
            // Google/Apple calendars.
            days() {
                const { year, month } = this.cursor;
                const first = new Date(year, month, 1);
                // Calendar starts on Sunday (weekday 0).
                const startOffset = first.getDay();
                const start = new Date(year, month, 1 - startOffset);

                const hd = this.holidayByDate();
                const lv = this.visibleLeavesByDate();

                const cells = [];
                for (let i = 0; i < 42; i++) {
                    const d = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
                    const iso = d.toISOString().slice(0, 10);
                    const dow = d.getDay();
                    cells.push({
                        iso,
                        day:       d.getDate(),
                        inMonth:   d.getMonth() === month,
                        isWeekend: dow === 5 || dow === 6,
                        isToday:   iso === this.todayIso,
                        isHoliday: !!hd[iso],
                        holiday:   hd[iso] || null,
                        leaves:    lv[iso] || [],
                    });
                }
                return cells;
            },

            leaveChipClass(userId) {
                return LEAVE_PALETTE[userId % LEAVE_PALETTE.length].chip;
            },
            leaveDotClass(userId) {
                return LEAVE_PALETTE[userId % LEAVE_PALETTE.length].dot;
            },

            // --- Holiday list helpers (carry-over from prior version) ---
            holidayYears() {
                return [...new Set(this.holidays.map(h => h.year))].sort((a, b) => b - a);
            },
            holidaysByYear(year) {
                return this.holidays.filter(h => h.year === year).sort((a, b) => b.date.localeCompare(a.date));
            },

            // --- Leave list helpers ---
            filteredLeaves() {
                if (this.filterUserId === 'none') return [];
                if (this.filterUserId === 'all')  return this.leaves;
                const uid = parseInt(this.filterUserId, 10);
                return this.leaves.filter(l => l.user_id === uid);
            },
            leavesByEmployee() {
                const groups = new Map();
                for (const l of this.filteredLeaves()) {
                    if (!groups.has(l.user_id)) {
                        groups.set(l.user_id, { user_id: l.user_id, user_name: l.user_name, items: [] });
                    }
                    groups.get(l.user_id).items.push(l);
                }
                for (const g of groups.values()) g.items.sort((a, b) => b.date.localeCompare(a.date));
                return [...groups.values()].sort((a, b) => a.user_name.localeCompare(b.user_name));
            },

            // --- Modal ---
            openAdd(type, dateIso = null) {
                // If user can only manage one kind, force it (don't let an
                // admin-less PM open the holiday tab).
                if (type === 'holiday' && !this.canManageHolidays) type = 'leave';
                if (type === 'leave'   && !this.canManageLeaves)   type = 'holiday';

                const seed = dateIso || this.firstDayInCursorOrToday();
                this.draft = {
                    type,
                    name: '',
                    user_id: (type === 'leave' && this.filterUserId !== 'all' && this.filterUserId !== 'none')
                        ? this.filterUserId : '',
                    date_from: seed,
                    date_to: '',
                };
                this.error = '';
                this.addOpen = true;
            },
            closeAdd() { this.addOpen = false; },
            firstDayInCursorOrToday() {
                const t = new Date(this.todayIso + 'T00:00:00');
                if (t.getFullYear() === this.cursor.year && t.getMonth() === this.cursor.month) return this.todayIso;
                const d = new Date(this.cursor.year, this.cursor.month, 1);
                return d.toISOString().slice(0, 10);
            },
            canSubmit() {
                if (!this.draft.date_from) return false;
                if (this.draft.type === 'holiday') return !!this.draft.name;
                return !!this.draft.user_id;
            },

            async submit() {
                this.busy = true; this.error = '';
                try {
                    const isHoliday = this.draft.type === 'holiday';
                    const url  = isHoliday ? '/holidays' : '/employee-leaves';
                    const body = isHoliday
                        ? {
                            name:      this.draft.name,
                            date_from: this.draft.date_from,
                            date_to:   this.draft.date_to || this.draft.date_from,
                          }
                        : {
                            user_id:   this.draft.user_id,
                            reason:    this.draft.name || null,
                            date_from: this.draft.date_from,
                            date_to:   this.draft.date_to || this.draft.date_from,
                          };
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(body),
                    });
                    if (!res.ok) {
                        const b = await res.json().catch(() => ({}));
                        throw new Error(b.message || 'Save failed.');
                    }
                    // Reload so the server reflects the recompute + hydrated
                    // names/weekdays for the new rows.
                    window.location.reload();
                } catch (e) {
                    this.error = e.message;
                } finally {
                    this.busy = false;
                }
            },

            async removeHoliday(h) {
                if (!this.canManageHolidays) return;
                if (!await confirmAction({ title: 'Delete holiday', message: `Delete "${h.name}" (${h.pretty})? This reschedules every affected task.`, confirmText: 'Delete' })) return;
                try {
                    const res = await fetch(`/holidays/${h.id}`, {
                        method: 'DELETE',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                    });
                    if (!res.ok) throw new Error('Delete failed.');
                    this.holidays = this.holidays.filter(x => x.id !== h.id);
                } catch (e) { toast(e.message, 'error'); }
            },

            async removeLeave(lv) {
                if (!this.canManageLeaves) return;
                if (!await confirmAction({ title: 'Delete leave', message: `Delete ${lv.user_name}'s leave on ${lv.pretty}? This reschedules their queue.`, confirmText: 'Delete' })) return;
                try {
                    const res = await fetch(`/employee-leaves/${lv.id}`, {
                        method: 'DELETE',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                    });
                    if (!res.ok) throw new Error('Delete failed.');
                    this.leaves = this.leaves.filter(x => x.id !== lv.id);
                } catch (e) { toast(e.message, 'error'); }
            },
        };
    }
    </script>
</x-layout>
