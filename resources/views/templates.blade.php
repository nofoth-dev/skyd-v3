@php
    use App\Models\Tsr;
    use App\Models\WorkflowTemplate;

    $templates = WorkflowTemplate::with(['tasks.tsr', 'tasks.prerequisites:id,name'])
        ->withCount('workflows')
        ->orderBy('name')
        ->get()
        ->map(fn ($t) => [
            'id'              => $t->id,
            'name'            => $t->name,
            'description'     => $t->description,
            'is_active'       => $t->is_active,
            'workflows_count' => $t->workflows_count,
            'tasks'           => $t->tasks->map(fn ($task) => [
                'id'            => $task->id,
                'parent_id'     => $task->parent_id,
                'tsr_id'        => $task->tsr_id,
                'tsr_name'      => $task->tsr?->name,
                'tsr_kind'      => $task->tsr?->kind,
                'tsr_hours'     => $task->tsr?->expect_hours,
                'tsr_method'    => $task->tsr?->method,
                'name'          => $task->name,
                'order'         => $task->order,
                'prerequisites' => $task->prerequisites->map(fn ($p) => [
                    'id'   => $p->id,
                    'name' => $p->name,
                ])->values()->all(),
            ])->values(),
        ]);

    $tsrs = Tsr::orderBy('kind')->orderBy('name')->get(['id', 'name', 'kind', 'method', 'expect_hours', 'parent_tsr_id']);

    $canManageTemplates = auth()->user()?->hasRole('admin', 'pm');
@endphp

<x-layout heading="Workflow Templates" subheading="Build once, apply forever · {{ $templates->count() }} templates">

    <div x-data="templatesPage({{ Js::from($templates) }}, {{ Js::from($tsrs) }})" class="space-y-5">

        {{-- ============ Top hero ============ --}}
        <section class="relative overflow-hidden rounded-3xl bg-slate-950 text-white px-6 py-7 sm:px-8 lift-in">
            <div class="absolute inset-0 aurora-anim opacity-95 pointer-events-none"></div>
            <div class="absolute -top-24 -right-12 h-72 w-72 rounded-full bg-violet-500/30 blur-3xl float-y"></div>
            <div class="absolute -bottom-24 -left-12 h-72 w-72 rounded-full bg-indigo-500/30 blur-3xl float-y" style="animation-delay:-4s"></div>
            <div class="grain rounded-3xl"></div>
            <div class="relative flex flex-col md:flex-row md:items-end md:justify-between gap-4">
                <div>
                    <div class="inline-flex items-center gap-2 text-[11px] uppercase tracking-[0.2em] text-indigo-100/80 mb-3 px-2.5 py-1 rounded-full bg-white/5 border border-white/10">
                        <span class="relative flex h-2 w-2">
                            <span class="absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-70 ring-pulse"></span>
                            <span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-300"></span>
                        </span>
                        Source of truth · structure lives here
                    </div>
                    <h2 class="text-2xl sm:text-3xl font-semibold tracking-tight leading-tight">
                        Build the <span class="text-gradient">workflow</span> here — projects &amp; CRM mirror it.
                    </h2>
                    <p class="mt-1.5 text-sm text-slate-300 max-w-xl">
                        Add / edit / remove main tasks on a template; subtasks come from the <a class="underline decoration-dotted hover:text-white" href="{{ route('tsr.page') }}">TSR catalog</a>. Apply a template to a project and the workflow self-starts.
                    </p>
                </div>
                @if($canManageTemplates)
                    <button @click="addingTemplate = true"
                            class="shine inline-flex items-center gap-1.5 text-sm font-semibold rounded-xl bg-white text-slate-900 hover:scale-[1.03] active:scale-100 transition px-4 py-2 shadow-lg">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m-8-8h16"/></svg>
                        New template
                    </button>
                @else
                    <span class="text-[11px] text-slate-300 px-2 py-1 rounded-lg bg-white/5 ring-1 ring-white/10">View-only · admin/PM edits</span>
                @endif
            </div>
        </section>

        <div class="grid grid-cols-12 gap-5">
            {{-- ============ Left rail: template list ============ --}}
            <aside class="col-span-12 lg:col-span-4 xl:col-span-3 space-y-3">

                @if($canManageTemplates)
                {{-- New-template inline form --}}
                <div x-show="addingTemplate" x-cloak x-transition
                     class="bg-white border-2 border-dashed border-indigo-300 rounded-2xl p-4 shadow-sm space-y-2">
                    <input x-model="newTemplate.name" placeholder="Workflow name * (e.g. Diamond)"
                           class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition">
                    <textarea x-model="newTemplate.description" placeholder="Description"
                              rows="2"
                              class="w-full text-sm border border-slate-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 transition"></textarea>
                    <div class="flex justify-end gap-2 pt-1">
                        <button @click="addingTemplate = false" class="text-xs text-slate-500 hover:text-slate-900 px-2 py-1.5">Cancel</button>
                        <button @click="createTemplate()" :disabled="!newTemplate.name"
                                class="text-xs font-semibold text-white bg-gradient-to-r from-emerald-500 to-teal-500 disabled:opacity-50 hover:scale-[1.03] rounded-lg px-3 py-1.5 transition">
                            Save
                        </button>
                    </div>
                    <div x-show="error" x-text="error" class="text-[11px] text-rose-600"></div>
                </div>
                @endif

                <template x-for="(t, i) in templates" :key="t.id">
                    <button @click="select(t)"
                            :class="t.id === selected?.id
                                      ? 'ring-2 ring-indigo-400 shadow-lg shadow-indigo-200/40 scale-[1.01]'
                                      : 'ring-1 ring-slate-200 hover:ring-slate-300 hover:shadow-md'"
                            class="lift-in w-full text-left bg-white rounded-2xl p-4 transition-all duration-200 relative overflow-hidden">
                        {{-- Workflow gradient accent (deterministic per template id) --}}
                        <div class="absolute inset-x-0 top-0 h-1" :class="accentClass(t)"></div>

                        <div class="flex items-center justify-between mb-1">
                            <span class="font-semibold tracking-tight" x-text="t.name"></span>
                        </div>
                        <p class="text-xs text-slate-500 leading-snug line-clamp-2" x-text="t.description ?? '—'"></p>
                        <div class="mt-3 flex items-center justify-between text-[10px] uppercase tracking-wide text-slate-400">
                            <span><span x-text="t.tasks.length"></span> tasks</span>
                            <span>·</span>
                            <span><span x-text="t.workflows_count"></span> projects</span>
                            <span x-show="!t.is_active" x-cloak
                                  class="ml-2 px-1.5 py-0.5 rounded bg-slate-100 text-slate-500">disabled</span>
                        </div>
                    </button>
                </template>
            </aside>

            {{-- ============ Right pane ============ --}}
            <section class="col-span-12 lg:col-span-8 xl:col-span-9">
                <template x-if="!selected">
                    <div class="bg-white border border-dashed border-slate-300 rounded-3xl p-16 text-center">
                        <div class="h-16 w-16 mx-auto rounded-2xl bg-gradient-to-br from-indigo-100 to-violet-100 text-indigo-500 flex items-center justify-center mb-4">
                            <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 4h14a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1V5a1 1 0 011-1zM5 14h14a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1v-4a1 1 0 011-1z"/></svg>
                        </div>
                        <h3 class="text-base font-semibold text-slate-800">Pick a template on the left</h3>
                        <p class="text-sm text-slate-400 mt-1">…or create a new one.</p>
                    </div>
                </template>

                <template x-if="selected">
                    <div class="space-y-5">

                        {{-- Template editable header. Admin/PM can edit fields
                             inline + delete the template. Engineers see it
                             read-only. --}}
                        <div class="lift-in bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                            <div class="px-6 py-5 border-b border-slate-100 flex items-center justify-between gap-3">
                                <div class="min-w-0 flex-1">
                                    <input class="w-full text-xl font-semibold tracking-tight bg-transparent border-0 px-0 focus:ring-0 focus:outline-none disabled:cursor-default"
                                           :disabled="!{{ $canManageTemplates ? 'true' : 'false' }}"
                                           x-model="selected.name" @change="saveTemplate('name')">
                                    <textarea rows="1"
                                              :disabled="!{{ $canManageTemplates ? 'true' : 'false' }}"
                                              class="w-full mt-1 text-sm text-slate-500 bg-transparent border-0 px-0 resize-none focus:ring-0 focus:outline-none"
                                              x-model="selected.description"
                                              @change="saveTemplate('description')"
                                              placeholder="Add a short description"></textarea>
                                </div>
                                @if($canManageTemplates)
                                    <button @click="removeTemplate()" class="shrink-0 inline-flex items-center gap-1 text-xs text-rose-600 hover:text-rose-700 hover:underline">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                        Delete template
                                    </button>
                                @else
                                    <span class="text-[10px] uppercase tracking-widest text-slate-400">read-only</span>
                                @endif
                            </div>

                            <div class="px-6 py-3 bg-slate-50/60 border-b border-slate-100 flex flex-wrap items-center gap-3 text-xs">
                                <label class="flex items-center gap-1.5 ml-auto" :class="{{ $canManageTemplates ? 'true' : 'false' }} ? 'cursor-pointer' : 'cursor-default'">
                                    <input type="checkbox" class="rounded border-slate-300 text-indigo-500 focus:ring-indigo-400 disabled:opacity-50"
                                           :disabled="!{{ $canManageTemplates ? 'true' : 'false' }}"
                                           x-model="selected.is_active" @change="saveTemplate('is_active')">
                                    <span class="text-[11px] text-slate-600" x-text="selected.is_active ? 'Active — available to apply' : 'Disabled'"></span>
                                </label>
                            </div>

                            {{-- View tabs --}}
                            <div class="px-6 pt-4 flex items-center gap-2 border-b border-slate-100">
                                <button @click="view = 'diagram'"
                                        :class="view === 'diagram' ? 'border-indigo-500 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'"
                                        class="text-sm font-medium px-3 py-2 border-b-2 transition">
                                    <span class="inline-flex items-center gap-1.5">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h6M14 6h6M4 12h6M14 12h6M4 18h6M14 18h6"/></svg>
                                        Diagram
                                    </span>
                                </button>
                                <button @click="view = 'list'"
                                        :class="view === 'list' ? 'border-indigo-500 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'"
                                        class="text-sm font-medium px-3 py-2 border-b-2 transition">
                                    <span class="inline-flex items-center gap-1.5">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                                        Tasks
                                    </span>
                                </button>
                                <div class="flex-1"></div>
                                @if($canManageTemplates)
                                    <button @click="addingTask = true"
                                            class="my-1.5 inline-flex items-center gap-1 text-xs font-semibold text-white bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500 hover:scale-[1.03] rounded-lg px-3 py-1.5 shadow transition">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m-8-8h16"/></svg>
                                        Add main task
                                    </button>
                                @endif
                            </div>

                            {{-- Add main task row. Templates only hold main tasks now —
                                 any subtask TSRs registered under the picked main TSR
                                 will materialize automatically when the template is
                                 applied to a project. --}}
                            <div x-show="addingTask" x-cloak x-transition class="px-6 py-4 bg-indigo-50/40 border-b border-indigo-100">
                                <div class="grid grid-cols-1 md:grid-cols-5 gap-2">
                                    <select x-model="newTask.tsr_id" @change="syncTaskName()"
                                            class="md:col-span-2 text-sm border-slate-300 rounded-lg px-3 py-2">
                                        <option value="">— Main TSR —</option>
                                        <template x-for="t in mainTsrsOnly()" :key="t.id">
                                            <option :value="t.id"
                                                    x-text="`${t.name} · ${t.method} · ${t.expect_hours}h`"></option>
                                        </template>
                                    </select>
                                    <input x-model="newTask.name" placeholder="Task name"
                                           class="md:col-span-3 text-sm border-slate-300 rounded-lg px-3 py-2">
                                </div>
                                <p class="text-[10px] text-slate-500 mt-1.5">Subtasks come from the <a href="{{ route('tsr.page') }}" class="text-indigo-600 hover:underline">TSR catalog</a> — register them under a main TSR there and they'll appear automatically.</p>
                                <div class="flex justify-end gap-2 mt-2">
                                    <button @click="addingTask = false" class="text-xs text-slate-500 px-2 py-1">Cancel</button>
                                    <button @click="createTask()" :disabled="!newTask.name"
                                            class="text-xs font-semibold text-white bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 rounded-lg px-3 py-1.5">
                                        Add main task
                                    </button>
                                </div>
                            </div>

                            {{-- ============ Diagram view (vertical tree) ============ --}}
                            <div x-show="view === 'diagram'" class="p-6">
                                <template x-if="selected.tasks.length === 0">
                                    <div class="text-center py-12 text-sm text-slate-400">
                                        No tasks in this template yet — click <strong>Add task</strong>.
                                    </div>
                                </template>
                                <template x-if="selected.tasks.length > 0">
                                    <div class="flex flex-col items-center pb-2 overflow-x-auto w-full">

                                        {{-- Root: Start --}}
                                        <div class="flex flex-col items-center">
                                            <div class="h-10 w-10 rounded-full bg-gradient-to-br from-emerald-400 to-teal-500 text-white flex items-center justify-center shadow-lg shadow-emerald-200/40">
                                                <svg class="h-4 w-4" fill="currentColor" viewBox="0 0 20 20"><path d="M4.5 4.5l11 5.5-11 5.5V4.5z"/></svg>
                                            </div>
                                            <span class="text-[10px] uppercase tracking-widest text-slate-400 mt-1.5">Start</span>
                                        </div>

                                        {{-- DAG layout: each layer is a row of cards that run in parallel.
                                             A layer-to-layer divider with a forking line conveys
                                             "after this row, those open in parallel." --}}
                                        <template x-for="(layer, li) in layeredTasks()" :key="`layer-${li}`">
                                            <div class="flex flex-col items-center w-full">

                                                {{-- Connector trunk + fan when layer has more than one card --}}
                                                <div class="flex flex-col items-center" aria-hidden="true">
                                                    <div class="h-6 w-px bg-slate-300"></div>
                                                    <template x-if="layer.length > 1">
                                                        <svg :viewBox="`0 0 ${Math.max(layer.length * 280, 280)} 28`"
                                                             :style="`width: ${Math.max(layer.length * 280, 280)}px; height: 28px;`"
                                                             fill="none" stroke="#cbd5e1" stroke-width="2">
                                                            {{-- horizontal rail spanning the layer width --}}
                                                            <line :x1="140" :y1="0" :x2="layer.length * 280 - 140" :y2="0" />
                                                            {{-- drop into each card center --}}
                                                            <template x-for="(_, ci) in layer" :key="ci">
                                                                <line :x1="140 + ci * 280" :y1="0" :x2="140 + ci * 280" :y2="28" />
                                                            </template>
                                                        </svg>
                                                    </template>
                                                </div>

                                                {{-- Layer label --}}
                                                <div class="text-[9px] uppercase tracking-[0.25em] text-slate-400 mb-2">
                                                    Layer <span x-text="li + 1"></span>
                                                    <span x-show="layer.length > 1" class="text-violet-600"> · parallel</span>
                                                </div>

                                                {{-- Cards in this layer side-by-side --}}
                                                <div class="flex items-start justify-center gap-6">
                                                    <template x-for="(task, i) in layer" :key="task.id">
                                                        <div class="flex flex-col items-center w-64 shrink-0">
                                                            <div :class="`lift-in lift-in-${(i % 5) + 1}`" class="w-full">
                                                                <div class="relative bg-white rounded-2xl border-2 border-violet-200 hover:border-indigo-300 hover:shadow-lg transition-all px-4 py-3">
                                                                    <div class="absolute -top-2.5 -left-2.5 h-7 w-7 rounded-full bg-gradient-to-br from-indigo-500 via-violet-500 to-fuchsia-500 text-white flex items-center justify-center text-[11px] font-semibold shadow-md ring-2 ring-white">
                                                                        <span x-text="task.order ?? '?'"></span>
                                                                    </div>
                                                                    <div class="flex items-center justify-between mb-1.5">
                                                                        <span x-show="task.tsr_method" x-text="task.tsr_method"
                                                                              class="text-[9px] uppercase tracking-widest px-1.5 py-0.5 rounded-full"
                                                                              :class="{
                                                                                  'bg-slate-100 text-slate-600':     task.tsr_method === 'Resp',
                                                                                  'bg-sky-100 text-sky-700':         task.tsr_method === 'waterfall',
                                                                                  'bg-emerald-100 text-emerald-700': task.tsr_method === 'agile',
                                                                                  'bg-amber-100 text-amber-700':     task.tsr_method === 'ops',
                                                                                  'bg-rose-100 text-rose-700':       task.tsr_method === 'Finance',
                                                                              }"></span>
                                                                        <span x-show="task.tsr_hours" class="text-[10px] tabular-nums text-slate-500">
                                                                            <span x-text="task.tsr_hours"></span>h
                                                                        </span>
                                                                    </div>
                                                                    <div class="text-sm font-semibold leading-tight" x-text="task.name"></div>
                                                                    <div class="text-[10px] text-slate-400 mt-1 truncate" x-text="task.tsr_name ?? '—'"></div>

                                                                    {{-- Upstream prereqs --}}
                                                                    <template x-if="(task.prerequisites ?? []).length > 0">
                                                                        <div class="mt-1.5 flex flex-wrap items-center gap-1">
                                                                            <span class="text-[9px] uppercase tracking-widest text-amber-700">↳ after</span>
                                                                            <template x-for="p in task.prerequisites" :key="p.id">
                                                                                <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-50 text-amber-700 ring-1 ring-amber-200"
                                                                                      x-text="p.name"></span>
                                                                            </template>
                                                                        </div>
                                                                    </template>
                                                                    <template x-if="(task.prerequisites ?? []).length === 0">
                                                                        <div class="mt-1.5 text-[10px] text-emerald-700">↳ entry · opens at start</div>
                                                                    </template>

                                                                    {{-- Downstream "unlocks" — what fires when this finishes --}}
                                                                    <template x-if="dependentsOfTask(task.id).length > 0">
                                                                        <div class="mt-1.5 flex flex-wrap items-center gap-1">
                                                                            <span class="text-[9px] uppercase tracking-widest text-sky-700">→ unlocks</span>
                                                                            <template x-for="d in dependentsOfTask(task.id)" :key="d.id">
                                                                                <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-sky-50 text-sky-700 ring-1 ring-sky-200"
                                                                                      x-text="d.name"></span>
                                                                            </template>
                                                                        </div>
                                                                    </template>
                                                                </div>
                                                            </div>

                                                            {{-- Subtask preview branch — auto-derived from TSR catalog. --}}
                                                            <template x-if="subtaskTsrsForTemplateTask(task).length > 0">
                                                                <div class="relative mt-2 mb-1 self-start ml-6">
                                                                    <div class="absolute left-0 top-0 bottom-2 w-px bg-slate-300" aria-hidden="true"></div>
                                                                    <div class="text-[9px] uppercase tracking-widest text-slate-400 mb-1 pl-4">
                                                                        Subtasks (<span x-text="subtaskTsrsForTemplateTask(task).length"></span>) · from TSR catalog
                                                                    </div>
                                                                    <div class="space-y-1.5 pl-4">
                                                                        <template x-for="sub in subtaskTsrsForTemplateTask(task)" :key="sub.id">
                                                                            <div class="relative">
                                                                                <div class="absolute -left-4 top-2.5 w-4 h-px bg-slate-300" aria-hidden="true"></div>
                                                                                <div class="bg-indigo-50/60 border border-indigo-200 rounded-lg px-2.5 py-1.5 w-52">
                                                                                    <div class="text-[12px] font-semibold leading-tight" x-text="sub.name"></div>
                                                                                    <div class="text-[10px] text-slate-500 mt-0.5 truncate flex items-center gap-1.5">
                                                                                        <span class="text-[9px] uppercase tracking-widest px-1 py-0.5 rounded bg-indigo-100 text-indigo-700">subtask</span>
                                                                                    </div>
                                                                                </div>
                                                                            </div>
                                                                        </template>
                                                                    </div>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>

                                        {{-- Merge fan into the Done node when last layer has parallel cards --}}
                                        <div class="flex flex-col items-center" aria-hidden="true">
                                            <template x-if="layeredTasks().length > 0 && layeredTasks()[layeredTasks().length - 1].length > 1">
                                                <svg :viewBox="`0 0 ${Math.max(layeredTasks()[layeredTasks().length-1].length * 280, 280)} 28`"
                                                     :style="`width: ${Math.max(layeredTasks()[layeredTasks().length-1].length * 280, 280)}px; height: 28px; margin-top: 4px;`"
                                                     fill="none" stroke="#cbd5e1" stroke-width="2">
                                                    {{-- vertical drops from each card to the rail --}}
                                                    <template x-for="(_, ci) in layeredTasks()[layeredTasks().length-1]" :key="ci">
                                                        <line :x1="140 + ci * 280" :y1="0" :x2="140 + ci * 280" :y2="28" />
                                                    </template>
                                                    <line :x1="140" :y1="28" :x2="layeredTasks()[layeredTasks().length-1].length * 280 - 140" :y2="28" />
                                                </svg>
                                            </template>
                                            <div class="h-6 w-px bg-slate-300"></div>
                                        </div>

                                        <div class="flex flex-col items-center">
                                            <div class="h-10 w-10 rounded-full bg-gradient-to-br from-indigo-500 via-violet-500 to-fuchsia-500 text-white flex items-center justify-center shadow-lg shadow-violet-300/40">
                                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                            </div>
                                            <span class="text-[10px] uppercase tracking-widest text-slate-400 mt-1.5">Done</span>
                                        </div>

                                        <div class="mt-4 text-[11px] text-slate-400 text-center max-w-md">
                                            Layers reflect the DAG: every task in a layer fires in parallel; the next layer waits for its prereqs.
                                        </div>
                                    </div>
                                </template>
                            </div>

                            {{-- ============ Editable task list ============ --}}
                            <div x-show="view === 'list'" class="p-6">
                                <table class="w-full text-sm">
                                    <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                        <tr>
                                            <th class="px-3 py-2.5 text-left w-12">#</th>
                                            <th class="px-3 py-2.5 text-left">Task</th>
                                            <th class="px-3 py-2.5 text-left">TSR</th>
                                            <th class="px-3 py-2.5 text-left">Method</th>
                                            <th class="px-3 py-2.5 text-right">Hours</th>
                                            <th class="px-3 py-2.5 text-left" title="Other main tasks that must finish before this one opens">Needs</th>
                                            <th class="px-3 py-2.5 w-12"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="task in orderedTemplateTasks()" :key="task.id">
                                            <tr class="border-t border-slate-100 hover:bg-slate-50/60"
                                                :class="[task._saving && 'opacity-60', task.parent_id ? 'bg-slate-50/40' : '']">
                                                <td class="px-3 py-1.5">
                                                    <input type="number" min="0"
                                                           :disabled="!{{ $canManageTemplates ? 'true' : 'false' }}"
                                                           class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-12 text-right tabular-nums focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-default"
                                                           x-model.number="task.order" @change="saveTask(task, 'order')">
                                                </td>
                                                <td class="px-3 py-1.5">
                                                    <div class="flex items-center gap-1.5" :class="task.parent_id ? 'pl-6' : ''">
                                                        <template x-if="task.parent_id">
                                                            <span class="text-slate-300 select-none" aria-hidden="true">└─</span>
                                                        </template>
                                                        <input class="bg-transparent border-0 px-1 py-0.5 -mx-1 rounded w-full font-medium focus:bg-white focus:ring-1 focus:ring-indigo-400 focus:outline-none disabled:cursor-default"
                                                               :disabled="!{{ $canManageTemplates ? 'true' : 'false' }}"
                                                               x-model="task.name" @change="saveTask(task, 'name')">
                                                        <template x-if="task.parent_id">
                                                            <span class="text-[9px] uppercase tracking-widest px-1.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700">subtask</span>
                                                        </template>
                                                    </div>
                                                </td>
                                                <td class="px-3 py-1.5 text-slate-500" x-text="task.tsr_name ?? '—'"></td>
                                                <td class="px-3 py-1.5 text-slate-500" x-text="task.tsr_method ?? '—'"></td>
                                                <td class="px-3 py-1.5 text-right tabular-nums text-slate-500" x-text="task.tsr_hours ?? '—'"></td>
                                                <td class="px-3 py-1.5">
                                                    <div class="flex items-center gap-1 flex-wrap">
                                                        {{-- Chip per existing prereq --}}
                                                        <template x-for="p in (task.prerequisites ?? [])" :key="p.id">
                                                            <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-50 text-amber-700 ring-1 ring-amber-200" x-text="p.name"></span>
                                                        </template>
                                                        @if($canManageTemplates)
                                                            <button @click="openPrereqs(task)" class="text-[10px] text-indigo-600 hover:underline"
                                                                    :title="(task.prerequisites ?? []).length > 0 ? 'Edit which tasks must finish before this one' : 'Pick prerequisite tasks'">
                                                                <span x-show="(task.prerequisites ?? []).length === 0">— pick —</span>
                                                                <span x-show="(task.prerequisites ?? []).length > 0">edit</span>
                                                            </button>
                                                        @endif
                                                        <template x-if="!{{ $canManageTemplates ? 'true' : 'false' }} && (task.prerequisites ?? []).length === 0">
                                                            <span class="text-[10px] text-slate-400">— entry point —</span>
                                                        </template>
                                                    </div>
                                                </td>
                                                <td class="px-3 py-1.5 text-right">
                                                    @if($canManageTemplates)
                                                        <button @click="removeTask(task)" class="text-slate-400 hover:text-rose-600" title="Remove this main task from the template">
                                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 7h12M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2m-7 0v12a2 2 0 002 2h4a2 2 0 002-2V7"/></svg>
                                                        </button>
                                                    @endif
                                                </td>
                                            </tr>
                                        </template>
                                        <tr x-show="selected.tasks.length === 0">
                                            <td colspan="7" class="py-8 text-center text-slate-400 text-xs">
                                                @if($canManageTemplates)
                                                    No tasks yet — click <strong>+ Add main task</strong>.
                                                @else
                                                    This template has no tasks yet.
                                                @endif
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="text-[11px] text-slate-400 text-center">
                            Apply this template to a project from the <a class="text-indigo-600 hover:underline" href="{{ route('projects.page') }}">Projects</a> page.
                        </div>
                    </div>
                </template>
            </section>
        </div>

        {{-- ============ Prerequisite picker modal ============ --}}
        @if($canManageTemplates)
        <div x-show="prereqOpen" x-cloak x-transition.opacity
             class="fixed inset-0 z-50 bg-slate-950/60 backdrop-blur-sm flex items-center justify-center p-4">
            <div @click.outside="closePrereqs()"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 scale-95"
                 x-transition:enter-end="opacity-100 scale-100"
                 class="bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-100">
                    <h3 class="text-base font-semibold">Pick prerequisites</h3>
                    <p class="text-xs text-slate-500"><span x-text="prereqTask?.name"></span> opens only after every task you tick below.</p>
                </div>
                <div class="p-5 max-h-80 overflow-y-auto">
                    <template x-if="prereqChoices().length === 0">
                        <div class="text-sm text-slate-400 text-center py-8">
                            No other tasks available — add more main tasks first, or this would create a cycle.
                        </div>
                    </template>
                    <ul class="space-y-1">
                        <template x-for="opt in prereqChoices()" :key="opt.id">
                            <li>
                                <label class="flex items-center gap-2.5 px-3 py-2 rounded-lg hover:bg-slate-50 cursor-pointer transition">
                                    <input type="checkbox"
                                           :value="opt.id"
                                           :checked="prereqSelected.includes(opt.id)"
                                           @change="togglePrereq(opt.id)"
                                           class="rounded border-slate-300 text-indigo-500 focus:ring-indigo-400">
                                    <span class="text-sm text-slate-700 flex-1" x-text="opt.name"></span>
                                    <span x-show="opt.tsr_method"
                                          class="text-[9px] uppercase tracking-widest px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-600"
                                          x-text="opt.tsr_method"></span>
                                </label>
                            </li>
                        </template>
                    </ul>
                </div>
                <div class="px-5 py-3 border-t border-slate-100 bg-slate-50/50 flex justify-between items-center">
                    <button @click="prereqSelected = []" class="text-xs text-slate-500 hover:underline">Clear all (entry point)</button>
                    <div class="flex gap-2">
                        <button @click="closePrereqs()" class="text-sm text-slate-600 hover:text-slate-900 px-4 py-1.5">Cancel</button>
                        <button @click="savePrereqs()" :disabled="prereqBusy"
                                class="text-sm font-semibold text-white bg-gradient-to-r from-emerald-500 to-teal-500 disabled:opacity-50 hover:scale-[1.02] rounded-xl px-4 py-1.5 shadow transition">
                            <span x-show="!prereqBusy">Save</span>
                            <span x-show="prereqBusy" x-cloak>Saving…</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        @endif
    </div>

    <script>
    function templatesPage(initialTemplates, tsrs) {
        return {
            templates: initialTemplates.map(t => ({ ...t, tasks: t.tasks.map(x => ({ ...x, _saving: false })) })),
            tsrs,
            selected: null,
            view: 'diagram',          // 'diagram' | 'list'
            addingTemplate: false,
            addingTask: false,
            error: '',
            newTemplate: { name: '', description: '' },
            newTask: { tsr_id: '', name: '' },

            // Prerequisite picker modal
            prereqOpen: false,
            prereqTask: null,
            prereqSelected: [],
            prereqBusy: false,

            init() { this.selected = this.templates[0] ?? null; },
            csrf() { return document.querySelector('meta[name=csrf-token]').content; },
            select(t) { this.selected = t; this.addingTask = false; },
            sortedTasks(arr) { return [...arr].sort((a, b) => (a.order ?? 0) - (b.order ?? 0)); },

            // Pick a gradient per template so each workflow stays visually
            // distinct even though there are no fixed tiers anymore. Indexed
            // by id so the same template always gets the same color.
            accentClass(t) {
                const palettes = [
                    'bg-gradient-to-r from-sky-400 via-indigo-500 to-violet-500',
                    'bg-gradient-to-r from-amber-400 via-orange-500 to-amber-400',
                    'bg-gradient-to-r from-yellow-300 via-amber-500 to-yellow-300',
                    'bg-gradient-to-r from-emerald-400 via-teal-500 to-cyan-500',
                    'bg-gradient-to-r from-rose-400 via-pink-500 to-fuchsia-500',
                    'bg-gradient-to-r from-slate-400 via-slate-500 to-slate-600',
                ];
                const id = Number(t?.id) || 0;
                return palettes[id % palettes.length];
            },

            topLevelTasks() {
                if (!this.selected) return [];
                return this.sortedTasks(this.selected.tasks.filter(t => !t.parent_id));
            },
            childrenOfTaskInTemplate(parentId) {
                if (!this.selected) return [];
                return this.sortedTasks(this.selected.tasks.filter(t => String(t.parent_id) === String(parentId)));
            },

            // DAG layout helpers --------------------------------------------
            // The layer of a task is the longest path from any root (a task
            // with no prerequisites). Tasks that share a layer can run in
            // parallel; the layer below depends on at least one task above.
            layerOf(task, seen = new Set()) {
                if (!task) return 0;
                if (seen.has(task.id)) return 0;       // cycle guard
                seen.add(task.id);
                const prereqs = task.prerequisites ?? [];
                if (prereqs.length === 0) return 0;
                let max = 0;
                for (const p of prereqs) {
                    const up = this.selected.tasks.find(t => t.id === p.id);
                    if (up) max = Math.max(max, this.layerOf(up, seen) + 1);
                }
                return max;
            },
            // Returns [[layer0_tasks], [layer1_tasks], ...] for the current
            // template — purely main tasks, no subtasks.
            layeredTasks() {
                const grouped = {};
                for (const t of this.topLevelTasks()) {
                    const L = this.layerOf(t);
                    (grouped[L] ||= []).push(t);
                }
                return Object.keys(grouped)
                    .map(k => parseInt(k, 10))
                    .sort((a, b) => a - b)
                    .map(k => grouped[k]);
            },
            // Tasks downstream of a given task (one hop), used to label
            // "→ unlocks" branches below each card.
            dependentsOfTask(taskId) {
                if (!this.selected) return [];
                return this.selected.tasks.filter(t =>
                    (t.prerequisites ?? []).some(p => p.id === taskId)
                );
            },
            // Subtasks aren't part of templates anymore — they live in the TSR
            // catalog. Look up subtask-kind TSRs registered under the main
            // task's TSR and render them as a preview branch.
            subtaskTsrsForTemplateTask(task) {
                if (!task?.tsr_id) return [];
                return this.tsrs
                    .filter(t => (t.kind ?? 'main') === 'subtask' && String(t.parent_tsr_id) === String(task.tsr_id))
                    .sort((a, b) => (a.name || '').localeCompare(b.name || ''));
            },
            // Templates only ever hold main tasks now — every row in
            // selected.tasks should be one. Kept as a helper for the diagram.
            orderedTemplateTasks() {
                return this.topLevelTasks();
            },
            // Templates only pick from main TSRs.
            mainTsrsOnly() {
                return this.tsrs.filter(t => (t.kind ?? 'main') !== 'subtask');
            },

            syncTaskName() {
                const t = this.tsrs.find(x => x.id == this.newTask.tsr_id);
                if (t && !this.newTask.name) this.newTask.name = t.name;
            },

            async createTemplate() {
                this.error = '';
                try {
                    const payload = Object.fromEntries(Object.entries(this.newTemplate).filter(([,v]) => v !== '' && v !== null));
                    const res = await fetch('/workflow-templates', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'failed');
                    const fresh = await res.json();
                    fresh.tasks = []; fresh.workflows_count = 0;
                    this.templates.push(fresh);
                    this.selected = fresh;
                    this.addingTemplate = false;
                    this.newTemplate = { name: '', description: '' };
                } catch (e) { this.error = e.message; }
            },

            async saveTemplate(field) {
                try {
                    const payload = {}; payload[field] = this.selected[field];
                    const res = await fetch(`/workflow-templates/${this.selected.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) throw new Error('save failed');
                } catch (e) { toast(e.message, "error"); }
            },

            async removeTemplate() {
                if (!await confirmAction({ title: 'Delete template', message: `Delete template "${this.selected.name}"?`, confirmText: 'Delete' })) return;
                const res = await fetch(`/workflow-templates/${this.selected.id}`, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': this.csrf() }});
                if (res.ok) {
                    this.templates = this.templates.filter(t => t.id !== this.selected.id);
                    this.selected = this.templates[0] ?? null;
                }
            },

            async createTask() {
                try {
                    const payload = {
                        tsr_id: this.newTask.tsr_id || null,
                        name: this.newTask.name,
                        order: this.topLevelTasks().length,
                    };
                    const res = await fetch(`/workflow-templates/${this.selected.id}/tasks`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'failed');
                    const fresh = await res.json();
                    const tsr = this.tsrs.find(x => x.id == fresh.tsr_id);
                    this.selected.tasks.push({
                        ...fresh,
                        tsr_name: tsr?.name, tsr_hours: tsr?.expect_hours, tsr_method: tsr?.method,
                        _saving: false,
                    });
                    this.addingTask = false;
                    this.newTask = { tsr_id: '', name: '' };
                } catch (e) { toast(e.message, "error"); }
            },

            async saveTask(task, field) {
                task._saving = true;
                try {
                    const payload = {}; payload[field] = task[field];
                    const res = await fetch(`/workflow-template-tasks/${task.id}`, {
                        method: 'PATCH',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify(payload),
                    });
                    if (!res.ok) throw new Error('save failed');
                } catch (e) { toast(e.message, "error"); } finally { task._saving = false; }
            },

            async removeTask(task) {
                if (!await confirmAction({ title: 'Remove task', message: `Remove "${task.name}" from this template?`, confirmText: 'Remove' })) return;
                const res = await fetch(`/workflow-template-tasks/${task.id}`, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': this.csrf() }});
                if (res.ok) {
                    this.selected.tasks = this.selected.tasks.filter(t => t.id !== task.id);
                    // Other tasks may have listed this one as a prereq — drop those edges client-side.
                    this.selected.tasks.forEach(t => {
                        t.prerequisites = (t.prerequisites ?? []).filter(p => p.id !== task.id);
                    });
                }
            },

            // ---- Prerequisite picker ----------------------------------------
            openPrereqs(task) {
                this.prereqTask = task;
                this.prereqSelected = (task.prerequisites ?? []).map(p => p.id);
                this.prereqOpen = true;
            },
            closePrereqs() {
                this.prereqOpen = false;
                this.prereqTask = null;
                this.prereqSelected = [];
            },
            togglePrereq(id) {
                const i = this.prereqSelected.indexOf(id);
                if (i >= 0) this.prereqSelected.splice(i, 1);
                else this.prereqSelected.push(id);
            },
            // Choices for the picker: every other top-level task in this
            // template, excluding the task itself and any task that already
            // depends on it (prevents trivial direct cycles).
            prereqChoices() {
                if (!this.prereqTask) return [];
                const forbids = new Set([this.prereqTask.id]);
                this.selected.tasks.forEach(t => {
                    if ((t.prerequisites ?? []).some(p => p.id === this.prereqTask.id)) {
                        forbids.add(t.id);
                    }
                });
                return this.topLevelTasks().filter(t => !forbids.has(t.id));
            },
            async savePrereqs() {
                this.prereqBusy = true;
                try {
                    const res = await fetch(`/workflow-template-tasks/${this.prereqTask.id}/prerequisites`, {
                        method: 'PUT',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf() },
                        body: JSON.stringify({ prerequisites: this.prereqSelected }),
                    });
                    if (!res.ok) {
                        const body = await res.json().catch(() => ({}));
                        throw new Error(body.message || `HTTP ${res.status}`);
                    }
                    const fresh = await res.json();
                    // Update local state with the server's view of prerequisites.
                    const row = this.selected.tasks.find(t => t.id === this.prereqTask.id);
                    if (row) row.prerequisites = (fresh.prerequisites ?? []).map(p => ({ id: p.id, name: p.name }));
                    this.closePrereqs();
                } catch (e) { toast('Save failed: ' + e.message, "error"); }
                finally { this.prereqBusy = false; }
            },
        };
    }
    </script>
</x-layout>
