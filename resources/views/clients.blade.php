@php
    use App\Models\client as ClientModel;

    // Mirrors ClientController::authorizeManager — admin / PM only.
    $canManageClients = auth()->user()?->hasRole('admin', 'pm') ?? false;

    $clients = ClientModel::withCount('projects')->latest()->get()->map(fn ($c) => [
        'id'             => $c->id,
        'name'           => $c->name,
        'email'          => $c->email,
        'phone'          => $c->phone,
        'address'        => $c->address,
        'priority'       => $c->priority,
        'projects_count' => $c->projects_count,
    ]);
@endphp

<x-layout heading="Clients" subheading="{{ $clients->count() }} total{{ $canManageClients ? ' · click any cell to edit' : ' · read-only' }}">

    <div x-data="clientsGrid({{ Js::from($clients) }})" class="space-y-5">

        <x-page-hero
            eyebrow="People"
            title='Your <span class="text-gradient">client</span> roster, live.'
            subtitle="Priority drives the R4 factor — Standard 100% · Priority 80% · Critical 65%."
            tone="rose">
            @if($canManageClients)
            <button @click="adding = true"
                    class="inline-flex items-center gap-1.5 text-sm font-semibold rounded-xl bg-white text-slate-900 hover:scale-[1.03] transition px-4 py-2 shadow-lg">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m-8-8h16"/></svg>
                New client
            </button>
            @endif
        </x-page-hero>

        {{-- Add form (inline) --}}
        <div x-show="adding" x-cloak x-transition
             class="bg-white border-2 border-dashed border-sky-300 rounded-xl p-4 shadow-sm">
            <div class="grid grid-cols-1 md:grid-cols-5 gap-2">
                <input x-model="draft.name"     placeholder="Name *"            class="text-sm border-slate-300 rounded-lg px-3 py-2">
                <input x-model="draft.email"    placeholder="Email"             class="text-sm border-slate-300 rounded-lg px-3 py-2">
                <input x-model="draft.phone"    placeholder="Phone"             class="text-sm border-slate-300 rounded-lg px-3 py-2">
                <input x-model="draft.address"  placeholder="Address"           class="text-sm border-slate-300 rounded-lg px-3 py-2">
                <select x-model="draft.priority" class="text-sm border-slate-300 rounded-lg px-3 py-2">
                    <option value="standard">standard</option>
                    <option value="priority">priority</option>
                    <option value="critical">critical</option>
                </select>
            </div>
            <div class="mt-3 flex items-center gap-2 justify-end">
                <button @click="adding = false; resetDraft()" class="text-xs text-slate-500 hover:text-slate-700 px-3 py-1.5">Cancel</button>
                <button @click="create()" :disabled="!draft.name"
                        class="text-xs font-medium text-white bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 rounded-lg px-3 py-1.5">
                    Save client
                </button>
            </div>
            <div x-show="error" x-text="error" class="mt-2 text-xs text-rose-600"></div>
        </div>

        {{-- Grid --}}
        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden lift-in lift-in-2">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-left">Name</th>
                        <th class="px-3 py-2 text-left">Email</th>
                        <th class="px-3 py-2 text-left">Phone</th>
                        <th class="px-3 py-2 text-left">Address</th>
                        <th class="px-3 py-2 text-left">Priority</th>
                        <th class="px-3 py-2 text-right">Projects</th>
                        <th class="px-3 py-2 w-12"></th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="row in rows" :key="row.id">
                        <tr class="border-t border-slate-100" :class="row._saving && 'opacity-60'">
                            <td class="px-3 py-1.5">
                                @if($canManageClients)
                                <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                       x-model="row.name" @change="save(row, 'name')">
                                @else
                                <span class="px-1 py-0.5 -mx-1" x-text="row.name"></span>
                                @endif
                            </td>
                            <td class="px-3 py-1.5">
                                @if($canManageClients)
                                <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                       x-model="row.email" @change="save(row, 'email')">
                                @else
                                <span class="px-1 py-0.5 -mx-1" x-text="row.email"></span>
                                @endif
                            </td>
                            <td class="px-3 py-1.5">
                                @if($canManageClients)
                                <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                       x-model="row.phone" @change="save(row, 'phone')">
                                @else
                                <span class="px-1 py-0.5 -mx-1" x-text="row.phone"></span>
                                @endif
                            </td>
                            <td class="px-3 py-1.5">
                                @if($canManageClients)
                                <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                       x-model="row.address" @change="save(row, 'address')">
                                @else
                                <span class="px-1 py-0.5 -mx-1" x-text="row.address"></span>
                                @endif
                            </td>
                            <td class="px-3 py-1.5">
                                @if($canManageClients)
                                <select class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded focus:bg-white focus:ring-1 focus:ring-sky-400 focus:outline-none"
                                        x-model="row.priority" @change="save(row, 'priority')">
                                    <option>standard</option>
                                    <option>priority</option>
                                    <option>critical</option>
                                </select>
                                @else
                                <span class="px-1 py-0.5 -mx-1 capitalize" x-text="row.priority"></span>
                                @endif
                            </td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-slate-500" x-text="row.projects_count"></td>
                            <td class="px-3 py-1.5 text-right">
                                @if($canManageClients)
                                <button @click="remove(row)" class="text-slate-400 hover:text-rose-600" title="Delete">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                </button>
                                @endif
                            </td>
                        </tr>
                    </template>
                    <tr x-show="rows.length === 0">
                        <td colspan="7" class="py-12 text-center text-slate-400">
                            @if($canManageClients)
                                No clients yet — click <strong>+ New Client</strong>.
                            @else
                                No clients yet.
                            @endif
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <script>
    function clientsGrid(initial) {
        return {
            rows: initial.map(r => ({ ...r, _saving: false })),
            adding: false,
            error: '',
            draft: { name: '', email: '', phone: '', address: '', priority: 'standard' },
            resetDraft() { this.draft = { name: '', email: '', phone: '', address: '', priority: 'standard' }; this.error = ''; },
            csrf() { return document.querySelector('meta[name=csrf-token]').content; },
            async create() {
                this.error = '';
                try {
                    const res = await fetch('/clients', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(this.draft),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || JSON.stringify(body.errors || body));
                    }
                    const fresh = await res.json();
                    this.rows.unshift({ ...fresh, projects_count: 0, _saving: false });
                    this.adding = false;
                    this.resetDraft();
                } catch (e) { this.error = e.message; }
            },
            async save(row, field) {
                row._saving = true;
                try {
                    const payload = {}; payload[field] = row[field];
                    const res = await fetch(`/clients/${row.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) throw new Error('save failed');
                } catch (e) { toast(e.message, "error"); } finally { row._saving = false; }
            },
            async remove(row) {
                if (!confirm(`Delete ${row.name}?`)) return;
                const res = await fetch(`/clients/${row.id}`, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                });
                if (res.ok) this.rows = this.rows.filter(r => r.id !== row.id);
            },
        };
    }
    </script>
</x-layout>
