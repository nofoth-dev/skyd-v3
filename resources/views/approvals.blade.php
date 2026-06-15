@php
    use App\Models\TaskCaseRequest;

    abort_unless(auth()->user()?->hasRole('admin', 'pm'), 403);

    $pending = TaskCaseRequest::with(['task.workflow.project.client', 'task.tsr', 'subtask', 'requester'])
        ->where('status', 'pending')
        ->orderBy('created_at')
        ->get();

    $recent = TaskCaseRequest::with(['task.workflow.project.client', 'subtask', 'requester', 'reviewer'])
        ->whereIn('status', ['approved', 'rejected'])
        ->latest('reviewed_at')
        ->limit(20)
        ->get();

    $caseTone = [
        'edit'     => 'bg-amber-100 text-amber-700',
        'redesign' => 'bg-rose-100 text-rose-700',
        'Normal'   => 'bg-slate-100 text-slate-600',
    ];

    // Pre-compose the hero title to avoid nested-quote parsing issues in component attrs.
    $heroTitle = $pending->count()
        . ' scope <span class="text-gradient">change'
        . ($pending->count() === 1 ? '' : 's')
        . '</span> waiting on you.';
@endphp

<x-layout heading="Approvals" subheading="{{ $pending->count() }} pending request{{ $pending->count() === 1 ? '' : 's' }} · review and decide">

    <div x-data="approvalsPage()" class="space-y-6">

        <x-page-hero
            eyebrow="Decisions"
            :title="$heroTitle"
            subtitle="Engineers can only request edit / redesign scope. Each request includes their reason. Approve to apply, reject to keep current scope."
            tone="amber">
        </x-page-hero>

        {{-- Pending --}}
        <section>
            <div class="flex items-center justify-between mb-3">
                <h3 class="text-sm font-semibold tracking-tight">Pending review</h3>
                <span class="text-xs text-slate-500">{{ $pending->count() }} item{{ $pending->count() === 1 ? '' : 's' }}</span>
            </div>

            @if($pending->isEmpty())
                <div class="bg-white border border-dashed border-slate-200 rounded-2xl p-12 text-center">
                    <div class="h-12 w-12 mx-auto rounded-2xl bg-emerald-50 text-emerald-600 flex items-center justify-center mb-3">
                        <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    </div>
                    <div class="text-sm font-medium text-slate-700">You're all caught up.</div>
                    <div class="text-xs text-slate-400 mt-1">No case-change requests waiting on you.</div>
                </div>
            @else
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    @foreach($pending as $r)
                        <article class="lift-in bg-white border border-slate-200 rounded-2xl shadow-sm overflow-hidden">
                            <div class="p-5">
                                <div class="flex items-start justify-between gap-3 mb-3">
                                    <div class="min-w-0">
                                        <div class="text-base font-semibold tracking-tight truncate">
                                            {{ $r->subtask?->name ?? $r->task?->name ?? '—' }}
                                            @if($r->subtask)
                                                <span class="ml-1 align-middle text-[10px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-indigo-50 text-indigo-600">subtask</span>
                                            @endif
                                        </div>
                                        <div class="text-xs text-slate-500 mt-0.5 truncate">
                                            @if($r->subtask)↳ {{ $r->task?->name ?? '—' }} · @endif{{ $r->task?->workflow?->project?->name ?? '—' }} · {{ $r->task?->workflow?->project?->client?->name ?? '—' }}
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-1.5 shrink-0">
                                        <span class="text-[10px] uppercase tracking-wide px-2 py-0.5 rounded-full {{ $caseTone[$r->from_case] ?? '' }}">
                                            {{ $r->from_case }}
                                        </span>
                                        <svg class="h-3.5 w-3.5 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                                        <span class="text-[10px] uppercase tracking-wide px-2 py-0.5 rounded-full {{ $caseTone[$r->to_case] ?? '' }}">
                                            {{ $r->to_case }}
                                        </span>
                                    </div>
                                </div>

                                <div class="bg-slate-50 rounded-xl px-3 py-2.5 mb-3">
                                    <div class="text-[10px] uppercase tracking-widest text-slate-400 mb-1">Reason from {{ $r->requester?->name }}</div>
                                    <p class="text-sm text-slate-700 leading-relaxed whitespace-pre-line">{{ $r->reason }}</p>
                                </div>

                                <div class="flex items-center justify-between text-[11px] text-slate-500 mb-3">
                                    <div class="flex items-center gap-2">
                                        <div class="h-6 w-6 rounded-full bg-gradient-to-br from-sky-400 to-indigo-500 text-white flex items-center justify-center text-[10px] font-semibold">
                                            {{ strtoupper(substr($r->requester?->name ?? '?', 0, 1)) }}
                                        </div>
                                        <span>{{ $r->requester?->name }} · {{ $r->requester?->role }}</span>
                                    </div>
                                    <span>{{ $r->created_at->diffForHumans() }}</span>
                                </div>

                                <textarea x-model="notes[{{ $r->id }}]"
                                          placeholder="Optional review note (visible to requester)…"
                                          rows="2"
                                          class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition mb-3"></textarea>

                                <div class="flex justify-end gap-2">
                                    <button @click="decide({{ $r->id }}, 'reject')" :disabled="busy[{{ $r->id }}]"
                                            class="text-sm font-medium px-4 py-1.5 rounded-lg border border-slate-300 text-slate-700 hover:bg-slate-50 disabled:opacity-50 transition">
                                        Reject
                                    </button>
                                    <button @click="decide({{ $r->id }}, 'approve')" :disabled="busy[{{ $r->id }}]"
                                            class="text-sm font-semibold px-4 py-1.5 rounded-lg text-white bg-gradient-to-r from-emerald-500 to-teal-500 hover:scale-[1.02] disabled:opacity-50 disabled:hover:scale-100 transition shadow-sm">
                                        <span x-show="!busy[{{ $r->id }}]">Approve</span>
                                        <span x-show="busy[{{ $r->id }}]" x-cloak>Working…</span>
                                    </button>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Recent decisions --}}
        @if($recent->count() > 0)
        <section>
            <div class="flex items-center justify-between mb-3">
                <h3 class="text-sm font-semibold tracking-tight">Recent decisions</h3>
                <span class="text-xs text-slate-500">{{ $recent->count() }} item{{ $recent->count() === 1 ? '' : 's' }} · expand a row to read or edit the review note</span>
            </div>
            <div class="bg-white border border-slate-200 rounded-2xl shadow-sm overflow-hidden divide-y divide-slate-100">
                @foreach($recent as $r)
                    <article x-data="{
                                open: false,
                                editing: false,
                                draft: @js($r->review_note ?? ''),
                                saved:  @js($r->review_note ?? ''),
                                busy: false,
                                csrf() { return document.querySelector('meta[name=csrf-token]').content; },
                                async save() {
                                    this.busy = true;
                                    try {
                                        const res = await fetch(`/case-requests/{{ $r->id }}/note`, {
                                            method: 'PATCH',
                                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                                            body: JSON.stringify({ note: this.draft || null }),
                                        });
                                        if (!res.ok) {
                                            const body = await res.json().catch(() => ({}));
                                            throw new Error(body.message || 'failed');
                                        }
                                        const fresh = await res.json();
                                        this.saved = fresh.review_note ?? '';
                                        this.draft = this.saved;
                                        this.editing = false;
                                    } catch (e) { toast(e.message, 'error'); }
                                    finally { this.busy = false; }
                                },
                                cancel() { this.draft = this.saved; this.editing = false; },
                                deleting: false,
                                async destroy() {
                                    if (! await confirmAction({ title: 'Delete request', message: 'Delete this request from history? This cannot be undone.', confirmText: 'Delete' })) return;
                                    this.deleting = true;
                                    try {
                                        const res = await fetch(`/case-requests/{{ $r->id }}`, {
                                            method: 'DELETE',
                                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                                        });
                                        if (!res.ok) {
                                            const body = await res.json().catch(() => ({}));
                                            throw new Error(body.message || 'failed');
                                        }
                                        this.$root.remove();
                                    } catch (e) { toast(e.message, 'error'); this.deleting = false; }
                                },
                             }"
                             class="px-4 py-3 hover:bg-slate-50/60 transition">
                        {{-- Summary row --}}
                        <button @click="open = !open" type="button" class="w-full text-left flex items-center gap-3">
                            <svg class="h-3.5 w-3.5 text-slate-400 transition-transform shrink-0" :class="open && 'rotate-90'"
                                 fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
                            </svg>
                            <div class="min-w-0 flex-1">
                                <div class="text-sm font-medium truncate">
                                    {{ $r->subtask?->name ?? $r->task?->name ?? '—' }}
                                    @if($r->subtask)<span class="text-[9px] uppercase tracking-wide text-indigo-500">· subtask</span>@endif
                                </div>
                                <div class="text-[11px] text-slate-500 truncate">
                                    {{ $r->task?->workflow?->project?->name ?? '—' }} · {{ $r->requester?->name }} requested
                                </div>
                            </div>
                            <span class="text-[10px] uppercase tracking-wide px-2 py-0.5 rounded-full {{ $caseTone[$r->from_case] ?? '' }} shrink-0">{{ $r->from_case }}</span>
                            <svg class="h-3 w-3 text-slate-400 shrink-0" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                            <span class="text-[10px] uppercase tracking-wide px-2 py-0.5 rounded-full {{ $caseTone[$r->to_case] ?? '' }} shrink-0">{{ $r->to_case }}</span>
                            <span class="text-[10px] uppercase tracking-wide px-2 py-0.5 rounded-full shrink-0
                                {{ $r->status === 'approved' ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700' }}">
                                {{ $r->status }}
                            </span>
                            <span class="text-[11px] text-slate-500 hidden sm:inline shrink-0">{{ $r->reviewer?->name ?? '—' }}</span>
                            <span class="text-[11px] text-slate-400 shrink-0">{{ optional($r->reviewed_at)?->diffForHumans() }}</span>
                            <template x-if="saved">
                                <span class="hidden md:inline text-[10px] uppercase tracking-wide px-1.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700 shrink-0" title="A review note is on file">note</span>
                            </template>
                        </button>

                        {{-- Expanded body --}}
                        <div x-show="open" x-cloak x-transition.opacity class="mt-3 ml-6 grid grid-cols-1 md:grid-cols-2 gap-3">
                            {{-- Engineer's original reason (read-only) --}}
                            <div class="bg-slate-50 rounded-xl px-3 py-2.5">
                                <div class="text-[10px] uppercase tracking-widest text-slate-400 mb-1">Reason from {{ $r->requester?->name }}</div>
                                <p class="text-sm text-slate-700 leading-relaxed whitespace-pre-line">{{ $r->reason ?? '—' }}</p>
                            </div>

                            {{-- Reviewer note: editable by admin/PM --}}
                            <div class="bg-white border border-slate-200 rounded-xl px-3 py-2.5">
                                <div class="flex items-center justify-between mb-1">
                                    <div class="text-[10px] uppercase tracking-widest text-slate-400">Review note</div>
                                    <div class="flex items-center gap-2">
                                        <template x-if="!editing">
                                            <button @click="editing = true" type="button"
                                                    class="text-[11px] text-indigo-600 hover:underline">
                                                <span x-text="saved ? 'Edit' : 'Add note'"></span>
                                            </button>
                                        </template>
                                        <template x-if="editing">
                                            <div class="flex items-center gap-2">
                                                <button @click="cancel()" type="button"
                                                        class="text-[11px] text-slate-500 hover:text-slate-700">Cancel</button>
                                                <button @click="save()" :disabled="busy" type="button"
                                                        class="text-[11px] font-semibold text-white bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 rounded-md px-2 py-0.5">
                                                    <span x-show="!busy">Save</span>
                                                    <span x-show="busy" x-cloak>Saving…</span>
                                                </button>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                                <template x-if="!editing">
                                    <p class="text-sm leading-relaxed whitespace-pre-line"
                                       :class="saved ? 'text-slate-700' : 'text-slate-400 italic'"
                                       x-text="saved || 'No note recorded. Click Add note to leave one.'"></p>
                                </template>
                                <template x-if="editing">
                                    <textarea x-model="draft" rows="3"
                                              placeholder="Why this decision? Visible to the requester."
                                              class="w-full text-sm border border-slate-200 rounded-lg px-2 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition"></textarea>
                                </template>
                                <div class="mt-1 text-[10px] text-slate-400">
                                    Decided by {{ $r->reviewer?->name ?? '—' }} · {{ optional($r->reviewed_at)?->format('Y-m-d H:i') }}
                                </div>
                            </div>

                            @if(auth()->user()?->hasRole('admin'))
                            {{-- Admin-only: prune an old request from history --}}
                            <div class="md:col-span-2 flex justify-end">
                                <button @click="destroy()" :disabled="deleting" type="button"
                                        class="inline-flex items-center gap-1.5 text-[11px] font-medium text-rose-600 hover:text-rose-700 hover:bg-rose-50 disabled:opacity-50 rounded-lg px-2.5 py-1 transition">
                                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                    <span x-show="!deleting">Delete request</span>
                                    <span x-show="deleting" x-cloak>Deleting…</span>
                                </button>
                            </div>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
        @endif
    </div>

    <script>
    function approvalsPage() {
        return {
            notes: {},
            busy: {},
            csrf() { return document.querySelector('meta[name=csrf-token]').content; },
            async decide(id, action) {
                this.busy[id] = true;
                try {
                    const res = await fetch(`/case-requests/${id}/${action}`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ note: this.notes[id] || null }),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || 'failed');
                    }
                    // Reload so the card disappears and the recent list updates server-side.
                    location.reload();
                } catch (e) {
                    toast(e.message, "error");
                } finally {
                    this.busy[id] = false;
                }
            },
        };
    }
    </script>
</x-layout>
