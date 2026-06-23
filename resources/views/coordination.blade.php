@php
    // The CoordinationController already gates this page to admin/PM; this
    // mirror just drives the inline-edit affordances (all real authorization
    // stays server-side on the /tasks/* and /subtasks/* endpoints).
    $canManage = auth()->user()?->hasRole('admin', 'pm') ?? false;
@endphp

<x-layout heading="Coordination" subheading="Tasks engineers have marked done — approve, edit or redesign, and pre-assign what's next to the strongest performer">

    <div x-data="coordinationGrid({{ Js::from($rows) }}, {{ Js::from($employees) }}, {{ Js::from($tsrs) }}, {{ Js::from($tsrEligibility) }}, {{ Js::from($delayStats) }})" class="space-y-5">

        <x-page-hero
            eyebrow="Delivery oversight"
            title='Finished work, <span class="text-gradient">awaiting your call</span>.'
            subtitle="Each row is a unit the engineer marked done — approve / edit / redesign, and pre-assign the next task to whoever is least delayed on that exact task type."
            tone="indigo">
        </x-page-hero>

        {{-- Summary chips --}}
        <div class="flex flex-wrap items-center gap-3 text-sm">
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-slate-100 text-slate-700">
                <span class="font-semibold tabular-nums" x-text="rows.length"></span> open
            </span>
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-rose-100 text-rose-700">
                <span class="font-semibold tabular-nums" x-text="dueCount()"></span> due for follow-up
            </span>
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-emerald-100 text-emerald-700">
                <span class="font-semibold tabular-nums" x-text="sentCount()"></span> marked sent
            </span>
        </div>

        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden lift-in lift-in-2">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2.5 text-left">Project</th>
                        <th class="px-3 py-2.5 text-left">Open task</th>
                        <th class="px-3 py-2.5 text-center" title="Reminder cycle progress. Fills toward the next nudge; full = due. Blank = no cycle set on the TSR.">Cycle</th>
                        <th class="px-3 py-2.5 text-center" title="Manual flag: data/documents sent to the client or a third party (e.g. the municipality).">Sent</th>
                        <th class="px-3 py-2.5 text-left">Done</th>
                        <th class="px-3 py-2.5 text-left" title="P · client-promised finish">Client expec.</th>
                        <th class="px-3 py-2.5 text-left">Assignee</th>
                        <th class="px-3 py-2.5 text-left">Next task</th>
                        <th class="px-3 py-2.5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="row in rows" :key="row.unit_id + (row.is_subtask ? 's' : 't')">
                        <tr class="border-t border-slate-100 align-top" :class="row._saving && 'opacity-60'">
                            {{-- Project --}}
                            <td class="px-3 py-2">
                                <a :href="`/projects-page/${row.project_id}`" class="font-medium text-indigo-600 hover:underline" x-text="row.project"></a>
                                <div class="text-[11px] text-slate-400" x-text="row.client ?? '—'"></div>
                            </td>

                            {{-- Open task --}}
                            <td class="px-3 py-2">
                                <div class="flex items-center gap-1.5">
                                    <span class="text-slate-700" x-text="row.task"></span>
                                    <template x-if="row.is_subtask">
                                        <span class="text-[9px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-indigo-50 text-indigo-600">subtask</span>
                                    </template>
                                </div>
                                <span class="inline-block mt-0.5 text-[10px] uppercase tracking-wide px-1.5 py-0.5 rounded-full"
                                      :class="row.status === 'in_progress' ? 'bg-sky-50 text-sky-700' : 'bg-emerald-50 text-emerald-700'"
                                      x-text="row.status"></span>
                                <span class="inline-block mt-0.5 ml-1 text-[10px] uppercase tracking-wide px-1.5 py-0.5 rounded-full"
                                      :class="row.ready ? 'bg-amber-50 text-amber-700' : 'bg-slate-50 text-slate-500'"
                                      :title="row.ready ? 'Engineer finished — awaiting your sign-off.' : 'Engineer still working.'"
                                      x-text="row.ready ? 'eng ✓' : 'eng…'"></span>
                            </td>

                            {{-- Cycle ring — only runs once the engineer is done (ready). --}}
                            <td class="px-3 py-2 text-center">
                                <template x-if="row.notification_cycle && row.ready">
                                    <div class="inline-flex flex-col items-center" :title="cycleTitle(row)">
                                        <svg class="h-7 w-7 -rotate-90" viewBox="0 0 24 24">
                                            <circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="3" class="text-slate-200"></circle>
                                            <circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"
                                                    :class="cycleColor(row)"
                                                    :stroke-dasharray="`${(cycleFrac(row) * 50.27).toFixed(2)} 50.27`"></circle>
                                        </svg>
                                        <span class="text-[10px] tabular-nums mt-0.5" :class="cycleColor(row)" x-text="cycleLabel(row)"></span>
                                    </div>
                                </template>
                                <template x-if="row.notification_cycle && !row.ready">
                                    <span class="text-[10px] text-slate-400"
                                          :title="`Reminder starts when the engineer marks this done, then every ${row.notification_cycle}d.`">waiting on eng.</span>
                                </template>
                                <template x-if="!row.notification_cycle">
                                    <span class="text-slate-300 text-xs" title="No notification cycle set on this TSR.">—</span>
                                </template>
                            </td>

                            {{-- Sent checkbox --}}
                            <td class="px-3 py-2 text-center">
                                <input type="checkbox" x-model="row.coordination_sent" @change="toggleSent(row)" :disabled="row._saving || !canManage"
                                       class="rounded border-slate-300 text-emerald-500 focus:ring-emerald-400 cursor-pointer disabled:cursor-not-allowed">
                            </td>

                            {{-- Done date --}}
                            <td class="px-3 py-2 text-slate-500 tabular-nums whitespace-nowrap" x-text="row.completed_at ?? '—'"></td>

                            {{-- Client expected (P) --}}
                            <td class="px-3 py-2 text-slate-500 tabular-nums whitespace-nowrap" x-text="row.client_expected_finish ?? '—'"></td>

                            {{-- Assignee --}}
                            <td class="px-3 py-2">
                                <template x-if="row.assignable && canManage">
                                    <div>
                                        <select x-model="row.assigned_to" @change="assign(row)"
                                                x-init="$nextTick(() => { $el.value = row.assigned_to })"
                                                :class="row.assigned_to ? 'text-slate-700' : 'text-amber-600'"
                                                class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded text-sm focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none">
                                            <option value="">— assign (best first) —</option>
                                            <template x-for="u in rankedFor(row.tsr_id, row.assigned_to)" :key="u.id">
                                                <option :value="u.id" x-text="u.name + delayLabel(u)"></option>
                                            </template>
                                        </select>
                                        <template x-if="row.needs_assignment">
                                            <span class="block text-[9px] uppercase tracking-wide text-amber-600 mt-0.5">needs assignment</span>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="!row.assignable || !canManage">
                                    <span class="text-sm" :class="row.assignee_name ? 'text-slate-700' : 'text-slate-400'"
                                          x-text="row.assignee_name ?? (row.is_subtask ? 'unassigned' : 'per subtask')"></span>
                                </template>
                            </td>

                            {{-- Next task — pre-assignable. A phase with subtasks
                                 expands to its children (we never assign the
                                 container phase directly). --}}
                            <td class="px-3 py-2 align-top">
                                <template x-if="row.next_task">
                                    <div>
                                        <div class="flex items-center gap-1.5">
                                            <span class="text-slate-500" x-text="row.next_task"></span>
                                            <span class="text-[9px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-500" x-text="row.next_status"></span>
                                            <template x-if="row.next_units && row.next_units.length > 1">
                                                <span class="text-[9px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-indigo-50 text-indigo-600"
                                                      x-text="`${row.next_units.length} subtasks`"></span>
                                            </template>
                                        </div>
                                        {{-- Pre-assign: the next task itself, or each subtask child. --}}
                                        <template x-if="canManage && row.next_units && row.next_units.length">
                                            <div class="mt-1 space-y-1">
                                                <template x-for="u in row.next_units" :key="(u.is_subtask ? 's' : 't') + '-' + u.unit_id">
                                                    <div class="flex items-center gap-1">
                                                        <template x-if="u.is_subtask">
                                                            <span class="text-[10px] text-indigo-400 shrink-0 max-w-[7rem] truncate" :title="u.name" x-text="'↳ ' + u.name"></span>
                                                        </template>
                                                        <select x-model="u.assigned_to" @change="assignNext(u)"
                                                                x-init="$nextTick(() => { $el.value = u.assigned_to })"
                                                                :class="u.assigned_to ? 'text-slate-700' : 'text-amber-600'"
                                                                class="bg-transparent border border-slate-200 px-1 py-0.5 rounded text-[11px] focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none">
                                                            <option value="">— assign (best first) —</option>
                                                            <template x-for="emp in rankedFor(u.tsr_id, u.assigned_to)" :key="emp.id">
                                                                <option :value="emp.id" x-text="emp.name + delayLabel(emp)"></option>
                                                            </template>
                                                        </select>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                                <span x-show="!row.next_task" class="text-slate-300">— last phase —</span>
                            </td>

                            {{-- Actions --}}
                            <td class="px-3 py-2 whitespace-nowrap text-right">
                                @if($canManage)
                                    {{-- approve/edit/redesign only once the engineer has finished;
                                         a needs-assignment row just wants an owner first. --}}
                                    <template x-if="row.ready">
                                        <span class="whitespace-nowrap">
                                            <button @click="approve(row)" class="text-xs px-2 py-0.5 text-emerald-600 hover:underline" title="Mark this unit done and open the next.">Approve</button>
                                            <button @click="rework(row, 'edit')" class="text-xs px-2 py-0.5 text-amber-600 hover:underline" title="Spawn an edit rework (original kept).">Edit</button>
                                            <button @click="rework(row, 'redesign')" class="text-xs px-2 py-0.5 text-rose-600 hover:underline" title="Spawn a redesign rework (original kept).">Redesign</button>
                                        </span>
                                    </template>
                                    <template x-if="!row.ready">
                                        <span class="text-[10px] uppercase tracking-wide text-amber-600">assign to start</span>
                                    </template>
                                @else
                                    <span class="text-xs text-slate-400">—</span>
                                @endif
                            </td>
                        </tr>
                    </template>
                    <tr x-show="rows.length === 0">
                        <td colspan="9" class="py-12 text-center text-slate-400">
                            Nothing awaiting a decision. When an engineer marks a task done, it shows here for approve / edit / redesign — with the next task ready to pre-assign.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <script>
    function coordinationGrid(initial, employees, tsrs, tsrEligibility, delayStats) {
        return {
            rows: initial.map(r => ({ ...r, _saving: false })),
            employees,
            tsrs,
            tsrEligibility,
            delayStats,
            // Mirrors the server-side admin/PM gate. Real authorization is still
            // enforced on every /tasks/* and /subtasks/* endpoint.
            canManage: {{ $canManage ? 'true' : 'false' }},

            csrf() { return document.querySelector('meta[name=csrf-token]').content; },

            // The endpoint base for a row's unit — subtasks route to /subtasks,
            // everything else to /tasks. Mirrors sheet.blade.php's split.
            unitUrl(row) { return row.is_subtask ? `/subtasks/${row.unit_id}` : `/tasks/${row.unit_id}`; },

            // ----- Assignee picker (ported from project-detail) -----
            tsrMethod(tsrId) {
                if (!tsrId) return null;
                const t = this.tsrs.find(x => String(x.id) === String(tsrId));
                return t ? t.method : null;
            },
            // accounting / finance → accountants; everything else → engineers + freelancers.
            executorPoolFor(tsrId) {
                const method = (this.tsrMethod(tsrId) || '').toLowerCase();
                return (method === 'accounting' || method === 'finance')
                    ? ['accountant']
                    : ['engineer', 'freelancer'];
            },
            eligibleFor(tsrId, keepAssignedId = null) {
                const allowed = tsrId ? this.tsrEligibility[String(tsrId)] : null;
                let base;
                if (allowed && allowed.length) {
                    base = this.employees.filter(u => allowed.includes(String(u.id)));
                } else {
                    const pool = this.executorPoolFor(tsrId);
                    base = this.employees.filter(u => (u.roles || []).some(r => pool.includes(r)));
                }
                if (keepAssignedId && !base.find(u => String(u.id) === String(keepAssignedId))) {
                    const current = this.employees.find(u => String(u.id) === String(keepAssignedId));
                    if (current) base = [{ ...current, name: current.name + ' (current)' }, ...base];
                }
                return base;
            },

            // Eligible employees for a TSR, decorated with their average delay on
            // THAT specific TSR and sorted best (least delay) first — so the
            // manager picks the strongest performer for this exact task (someone
            // can be sharp on one TSR yet chronically late on another). Employees
            // with no history on the TSR sort to the bottom.
            rankedFor(tsrId, keepAssignedId = null) {
                const stats = this.delayStats[String(tsrId)] || {};
                const decorated = this.eligibleFor(tsrId, keepAssignedId).map(u => {
                    const s = stats[String(u.id)];
                    return {
                        ...u,
                        avgDelay: s ? s.avg : null,
                        delayCount: s ? s.count : 0,
                        _isCurrent: keepAssignedId != null && String(u.id) === String(keepAssignedId),
                    };
                });
                return decorated.sort((a, b) => {
                    // Pin the already-assigned person to the top — never bury the current pick.
                    if (a._isCurrent !== b._isCurrent) return a._isCurrent ? -1 : 1;
                    // "Reliable" = a real average over >= 2 samples. One-off and
                    // no-history sort below, so a single lucky finish can't crown
                    // an engineer over a well-sampled steady performer.
                    const ra = a.avgDelay !== null && a.delayCount >= 2;
                    const rb = b.avgDelay !== null && b.delayCount >= 2;
                    if (ra !== rb) return ra ? -1 : 1;
                    const ha = a.avgDelay !== null, hb = b.avgDelay !== null;
                    if (ha !== hb) return ha ? -1 : 1;    // some history before none
                    if (a.avgDelay === null) return 0;
                    return a.avgDelay - b.avgDelay;         // least delay first
                });
            },
            delayLabel(u) {
                if (u.avgDelay === null) return ' — no history';
                const d = u.avgDelay;
                const tag = d > 0 ? `${d}d late` : (d < 0 ? `${Math.abs(d)}d early` : 'on time');
                const thin = u.delayCount < 2 ? ' · low data' : '';
                return ` — avg ${tag} (${u.delayCount})${thin}`;
            },

            // ----- Reminder cycle ring -----
            // anchor = last reminder, else when the ENGINEER marked done; the
            // fraction fills toward the next nudge. The command
            // (coordination:notify-cycles) is the real trigger — this mirrors it.
            // The ring only renders when row.ready, so a missing anchor means 0.
            cycleElapsedDays(row) {
                const anchor = row.coordination_notified_at || row.employee_done_at;
                if (!anchor) return 0;
                const ms = Date.now() - new Date(anchor).getTime();
                return ms / 86400000;
            },
            cycleFrac(row) {
                const cycle = Number(row.notification_cycle);
                if (!cycle) return 0;
                return Math.min(Math.max(this.cycleElapsedDays(row) / cycle, 0), 1);
            },
            cycleIsDue(row) {
                const cycle = Number(row.notification_cycle);
                return cycle ? this.cycleElapsedDays(row) >= cycle : false;
            },
            cycleColor(row) {
                if (this.cycleIsDue(row)) return 'text-rose-500';
                return this.cycleFrac(row) >= 0.7 ? 'text-amber-500' : 'text-emerald-500';
            },
            cycleLabel(row) {
                const cycle = Number(row.notification_cycle);
                if (!cycle) return '';
                if (this.cycleIsDue(row)) return 'due';
                const left = Math.max(0, Math.ceil(cycle - this.cycleElapsedDays(row)));
                return `${left}d`;
            },
            cycleTitle(row) {
                const cycle = Number(row.notification_cycle);
                const elapsed = Math.floor(this.cycleElapsedDays(row));
                return this.cycleIsDue(row)
                    ? `Overdue — admin/PM are reminded every ${cycle}d (since the engineer finished) until this is approved, edited or redesigned.`
                    : `${elapsed}d since the engineer finished · ${cycle}d reminder cycle.`;
            },

            dueCount() { return this.rows.filter(r => r.ready && r.notification_cycle && this.cycleIsDue(r)).length; },
            sentCount() { return this.rows.filter(r => r.coordination_sent).length; },

            // ----- Mutations (reuse existing endpoints) -----
            async toggleSent(row) {
                row._saving = true;
                try {
                    const res = await fetch(this.unitUrl(row), {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ coordination_sent: row.coordination_sent }),
                    });
                    if (!res.ok) {
                        const b = await res.json().catch(() => ({}));
                        throw new Error(b.message || (b.errors ? Object.values(b.errors).flat().join(' ') : `HTTP ${res.status}`));
                    }
                } catch (e) {
                    row.coordination_sent = !row.coordination_sent; // revert
                    toast(e.message, 'error');
                } finally { row._saving = false; }
            },
            async assign(row) {
                row._saving = true;
                const previous = row.assignee_name;
                try {
                    const res = await fetch(this.unitUrl(row), {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ assigned_to: row.assigned_to === '' ? null : row.assigned_to }),
                    });
                    if (!res.ok) {
                        const b = await res.json().catch(() => ({}));
                        throw new Error(b.message || (b.errors ? Object.values(b.errors).flat().join(' ') : `HTTP ${res.status}`));
                    }
                    location.reload(); // refresh assignee name + any schedule shift
                } catch (e) {
                    toast(e.message, 'error');
                    location.reload(); // re-sync the dropdown to the persisted value
                } finally { row._saving = false; }
            },
            // Pre-assign the NEXT task (or one of its subtask children). Same
            // /tasks|/subtasks PATCH as assign(); the unit may still be locked —
            // assignment just sets the owner + recomputes its schedule, it does
            // not open the task.
            async assignNext(unit) {
                const url = unit.is_subtask ? `/subtasks/${unit.unit_id}` : `/tasks/${unit.unit_id}`;
                try {
                    const res = await fetch(url, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ assigned_to: unit.assigned_to === '' ? null : unit.assigned_to }),
                    });
                    if (!res.ok) {
                        const b = await res.json().catch(() => ({}));
                        throw new Error(b.message || (b.errors ? Object.values(b.errors).flat().join(' ') : `HTTP ${res.status}`));
                    }
                    location.reload();
                } catch (e) {
                    toast(e.message, 'error');
                    location.reload();
                }
            },
            async approve(row) {
                const res = await fetch(`${this.unitUrl(row)}/complete`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                });
                if (!res.ok) {
                    const b = await res.json().catch(() => ({}));
                    toast(b.message || `Couldn't approve (HTTP ${res.status}).`, 'error');
                    return;
                }
                location.reload();
            },
            async rework(row, to) {
                try {
                    const res = await fetch(`${this.unitUrl(row)}/rework`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ to_case: to }),
                    });
                    if (!res.ok) {
                        const b = await res.json().catch(() => ({}));
                        throw new Error(b.message || (b.errors ? Object.values(b.errors).flat().join(' ') : 'Rework failed'));
                    }
                    location.reload();
                } catch (e) {
                    toast(e.message, 'error');
                }
            },
        };
    }
    </script>
</x-layout>
