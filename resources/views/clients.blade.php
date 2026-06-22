@php
    use App\Models\client as ClientModel;

    // Mirrors ClientController::authorizeManager — admin / PM only.
    $canManageClients = auth()->user()?->hasRole('admin', 'pm') ?? false;

    $clients = ClientModel::withCount('projects')->latest()->get()->map(fn ($c) => [
        'id'             => $c->id,
        'name'           => $c->name,
        'email'          => $c->email,
        'phone'          => $c->phone,
        'status'         => $c->status,
        'projects_count' => $c->projects_count,
    ]);

    // Templates for the prospect → client conversion (pick e.g. Gold).
    $templates = \App\Models\WorkflowTemplate::orderBy('name')
        ->get(['id', 'name'])
        ->map(fn ($t) => ['id' => (int) $t->id, 'name' => $t->name])
        ->all();
@endphp

<x-layout heading="Clients" subheading="{{ $clients->count() }} total{{ $canManageClients ? ' · click any cell to edit' : ' · read-only' }}">

    <div x-data="clientsGrid({{ Js::from($clients) }}, {{ Js::from($templates) }})" class="space-y-5">

        <x-page-hero
            eyebrow="People"
            title='Your <span class="text-gradient">client</span> roster, live.'
            subtitle="Contacts only — project priority &amp; site address now live on each project."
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
            <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
                <input x-model="draft.name"     placeholder="Name *"            class="text-sm border-slate-300 rounded-lg px-3 py-2">
                <input x-model="draft.email"    placeholder="Email"             class="text-sm border-slate-300 rounded-lg px-3 py-2">
                <input x-model="draft.phone"    placeholder="Phone"             class="text-sm border-slate-300 rounded-lg px-3 py-2">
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
                        <th class="px-3 py-2 text-left">Status</th>
                        <th class="px-3 py-2 text-right">Projects</th>
                        <th class="px-3 py-2 w-32"></th>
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
                                <span class="px-2 py-0.5 rounded-full text-[10px] uppercase tracking-wide font-semibold"
                                      :class="row.status === 'prospect' ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700'"
                                      x-text="row.status"></span>
                            </td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-slate-500" x-text="row.projects_count"></td>
                            <td class="px-3 py-1.5 text-right whitespace-nowrap">
                                @if($canManageClients)
                                <template x-if="row.status === 'prospect'">
                                    <button @click="openConvert(row)"
                                            class="text-xs font-semibold text-emerald-600 hover:underline mr-3">Convert</button>
                                </template>
                                <button @click="remove(row)" class="text-slate-400 hover:text-rose-600 align-middle" title="Delete">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                </button>
                                @endif
                            </td>
                        </tr>
                    </template>
                    <tr x-show="rows.length === 0">
                        <td colspan="6" class="py-12 text-center text-slate-400">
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

        {{-- ===== Convert prospect → client modal ===== --}}
        <div x-show="convertOpen" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div @click.outside="convertOpen = false" class="bg-white rounded-2xl shadow-2xl w-full max-w-md">
                <div class="px-6 py-4 border-b border-slate-100">
                    <h2 class="text-base font-semibold tracking-tight">Convert
                        <span class="text-emerald-600" x-text="convertDraft.client_name"></span> to a client</h2>
                    <p class="text-xs text-slate-500 mt-0.5">Creates their first project from a workflow template and starts it.</p>
                </div>
                <div class="px-6 py-5 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">Workflow template <span class="text-rose-500">*</span></label>
                        <select x-model.number="convertDraft.template_id"
                                class="w-full text-sm border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-emerald-400 focus:border-emerald-400">
                            <option :value="null">— select template —</option>
                            <template x-for="t in templates" :key="t.id">
                                <option :value="t.id" x-text="t.name"></option>
                            </template>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">Project name</label>
                        <input x-model="convertDraft.project_name" :placeholder="convertDraft.client_name + ' — Project'"
                               class="w-full text-sm border-slate-300 rounded-lg px-3 py-2">
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1">LOD</label>
                            <select x-model="convertDraft.lod" class="w-full text-sm border-slate-300 rounded-lg px-2 py-2">
                                <option value="200">200</option><option value="300">300</option><option value="400">400</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1">Area m²</label>
                            <input type="number" x-model.number="convertDraft.area" class="w-full text-sm border-slate-300 rounded-lg px-2 py-2 tabular-nums">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-600 mb-1">Priority</label>
                            <select x-model="convertDraft.priority" class="w-full text-sm border-slate-300 rounded-lg px-2 py-2">
                                <option value="standard">standard</option><option value="priority">priority</option><option value="critical">critical</option>
                            </select>
                        </div>
                    </div>
                    <div x-show="convertError" x-cloak class="text-xs text-rose-600" x-text="convertError"></div>
                </div>
                <div class="px-6 py-3 border-t border-slate-100 flex justify-end gap-2">
                    <button @click="convertOpen = false" class="text-xs text-slate-500 hover:text-slate-700 px-3 py-1.5">Cancel</button>
                    <button @click="doConvert()" :disabled="!convertDraft.template_id || converting"
                            class="text-xs font-medium text-white bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 rounded-lg px-3 py-1.5">
                        <span x-show="!converting">Convert</span><span x-show="converting" x-cloak>Converting…</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
    function clientsGrid(initial, templates) {
        return {
            rows: initial.map(r => ({ ...r, _saving: false })),
            adding: false,
            error: '',
            draft: { name: '', email: '', phone: '' },
            templates,
            convertOpen: false,
            converting: false,
            convertError: '',
            convertDraft: { client_id: null, client_name: '', template_id: null, project_name: '', lod: '300', area: 400, priority: 'standard' },
            resetDraft() { this.draft = { name: '', email: '', phone: '' }; this.error = ''; },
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
                if (!await confirmAction({ title: 'Delete client', message: `Delete "${row.name}"? This can't be undone.`, confirmText: 'Delete' })) return;
                const res = await fetch(`/clients/${row.id}`, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                });
                if (res.ok) this.rows = this.rows.filter(r => r.id !== row.id);
            },
            openConvert(row) {
                this.convertDraft = {
                    client_id: row.id, client_name: row.name, template_id: null,
                    project_name: '', lod: '300', area: 400, priority: 'standard',
                };
                this.convertError = '';
                this.convertOpen = true;
            },
            async doConvert() {
                this.converting = true; this.convertError = '';
                try {
                    const res = await fetch(`/clients/${this.convertDraft.client_id}/convert`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({
                            template_id:  this.convertDraft.template_id,
                            project_name: this.convertDraft.project_name || null,
                            lod:          this.convertDraft.lod,
                            area:         this.convertDraft.area,
                            priority:     this.convertDraft.priority,
                        }),
                    });
                    if (!res.ok) {
                        const b = await res.json().catch(() => ({}));
                        throw new Error(b.message || JSON.stringify(b.errors || b));
                    }
                    // Flip the row in place: now a real client with one project.
                    const row = this.rows.find(r => r.id === this.convertDraft.client_id);
                    if (row) { row.status = 'client'; row.projects_count = (row.projects_count || 0) + 1; }
                    this.convertOpen = false;
                    if (window.toast) toast('Prospect converted — project created from template.', 'success');
                } catch (e) { this.convertError = e.message; } finally { this.converting = false; }
            },
        };
    }
    </script>
</x-layout>
