@php
    abort_unless(auth()->user()?->hasRole('admin'), 403, 'Only admins can manage rules.');

    // Mirror $factors but use the ordered {key,value} lists for the lookup tables
    // so Alpine can add/remove rows like spreadsheet rows.
    $initial = [
        'case' => [
            'Normal'   => (float) ($factors['case']['Normal'] ?? 1.0),
            'edit'     => (float) ($factors['case']['edit'] ?? 0.27),
            'redesign' => (float) ($factors['case']['redesign'] ?? 0.79),
        ],
        'priority' => [
            'standard' => (float) ($factors['priority']['standard'] ?? 1.0),
            'priority' => (float) ($factors['priority']['priority'] ?? 0.8),
            'critical' => (float) ($factors['priority']['critical'] ?? 0.65),
        ],
        'area' => [
            'baseline' => (int) ($factors['area']['baseline'] ?? 400),
            'lookup'   => $areaLookup,
        ],
        'lod' => [
            'baseline' => (int) ($factors['lod']['baseline'] ?? 300),
            'lookup'   => $lodLookup,
        ],
        'kpi' => [
            'scale'          => (float) ($factors['kpi']['scale'] ?? 4),
            'fallback_hours' => (float) ($factors['kpi']['fallback_hours'] ?? 8),
            'area_baseline'  => (float) ($factors['kpi']['area_baseline'] ?? 400),
            'area_span'      => (float) ($factors['kpi']['area_span'] ?? 800),
        ],
    ];

    // Per-rule colour accents (badge + left spine) — rules differentiate at a glance.
    $tones = [
        'indigo'  => ['badge' => 'bg-indigo-50 text-indigo-600 ring-indigo-200',   'spine' => 'border-l-indigo-400'],
        'rose'    => ['badge' => 'bg-rose-50 text-rose-600 ring-rose-200',          'spine' => 'border-l-rose-400'],
        'emerald' => ['badge' => 'bg-emerald-50 text-emerald-600 ring-emerald-200', 'spine' => 'border-l-emerald-400'],
        'sky'     => ['badge' => 'bg-sky-50 text-sky-600 ring-sky-200',             'spine' => 'border-l-sky-400'],
        'violet'  => ['badge' => 'bg-violet-50 text-violet-600 ring-violet-200',    'spine' => 'border-l-violet-400'],
    ];

    // Shared cell class strings — keep the spreadsheet feel consistent.
    // Editable cells: borderless until focus, then a soft indigo ring (mirrors sheet.blade.php).
    $cell = 'w-full bg-transparent rounded-md border border-transparent px-2.5 py-1.5 text-sm text-right tabular-nums text-slate-900 transition hover:bg-slate-50 hover:border-slate-200 focus:bg-white focus:border-indigo-300 focus:ring-2 focus:ring-indigo-400/60 focus:outline-none';
    $mul  = 'w-24 bg-transparent rounded-md border border-transparent px-2.5 py-1.5 text-sm text-right tabular-nums font-medium text-slate-900 transition hover:bg-slate-50 hover:border-slate-200 focus:bg-white focus:border-indigo-300 focus:ring-2 focus:ring-indigo-400/60 focus:outline-none';
    $thLabel = 'text-[10px] font-semibold uppercase tracking-[0.16em] text-slate-400';
@endphp

<x-layout heading="Rules" subheading="Four-rule hour model · admin only">

    <x-page-hero
        eyebrow="Admin · Rules"
        title='The four factors behind <span class="text-gradient">every hour</span>.'
        subtitle="Tune R1 Case · R2 Area · R3 LOD · R4 Priority and the KPI parameters. Saving recomputes K and reschedules every active task."
        tone="indigo">
        @if($lastEditedBy || $lastEditedAt)
            <div class="rounded-2xl glass-strong px-4 py-3 text-right">
                <div class="text-[10px] uppercase tracking-[0.22em] text-indigo-200/90">Last edited</div>
                <div class="text-sm font-semibold text-white mt-0.5">{{ $lastEditedBy ?? '—' }}</div>
                @if($lastEditedAt)
                    <div class="text-[11px] text-slate-300 mt-0.5">{{ $lastEditedAt }}</div>
                @endif
            </div>
        @endif
    </x-page-hero>

    <div x-data="rulesPage({{ Js::from($initial) }})" class="mt-6 space-y-6">

        {{-- Warning banner --}}
        <div class="rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3 flex items-start gap-3 lift-in lift-in-1">
            <span class="grid h-8 w-8 shrink-0 place-items-center rounded-xl bg-amber-100 ring-1 ring-amber-300/70">
                <svg class="h-4 w-4 text-amber-600" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86l-8.48 14.7A1 1 0 002.66 20h18.68a1 1 0 00.85-1.44l-8.48-14.7a1 1 0 00-1.72 0z"/>
                </svg>
            </span>
            <p class="text-sm text-amber-900 leading-relaxed">
                Saving recomputes <strong>expected hours (K)</strong> and reschedules <strong>every active task across all engineers</strong>.
                This can take a moment — please don't close the page while it runs.
            </p>
        </div>

        {{-- The board: four rules in a tidy two-column grid of data tables. --}}
        <div class="grid gap-5 lg:grid-cols-2">

            {{-- R1 · Case --}}
            <div class="bento overflow-hidden border-l-4 {{ $tones['indigo']['spine'] }} lift-in lift-in-2">
                <div class="flex items-center gap-3 border-b border-slate-100 px-5 py-3.5">
                    <span class="grid h-8 min-w-8 place-items-center rounded-lg px-2 text-xs font-bold tracking-wider ring-1 {{ $tones['indigo']['badge'] }}">R1</span>
                    <div class="min-w-0">
                        <h3 class="text-sm font-semibold text-slate-900">Case factor</h3>
                        <p class="truncate text-xs text-slate-500">Scales client hours K when scope shrinks.</p>
                    </div>
                </div>
                <table class="w-full">
                    <thead>
                        <tr class="bg-slate-50/70">
                            <th class="px-5 py-2 text-left {{ $thLabel }}">Case</th>
                            <th class="px-3 py-2 text-right {{ $thLabel }}">Factor</th>
                            <th class="w-1/3 px-5 py-2 text-left {{ $thLabel }}">Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $caseRows = [
                                'Normal'   => ['Normal', 'Ideal — no penalty'],
                                'edit'     => ['Edit', 'Reduced scope'],
                                'redesign' => ['Redesign', 'Partial rework'],
                            ];
                        @endphp
                        @foreach($caseRows as $k => $meta)
                            <tr class="border-t border-slate-100 odd:bg-white even:bg-slate-50/40">
                                <td class="px-5 py-1.5 text-sm font-medium text-slate-700">{{ $meta[0] }}</td>
                                <td class="px-3 py-1.5">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <span class="select-none text-xs text-slate-300">×</span>
                                        <input type="number" step="0.01" min="0" max="10"
                                               x-model.number="form.case['{{ $k }}']"
                                               aria-label="Case factor · {{ $meta[0] }}"
                                               class="{{ $mul }}">
                                    </div>
                                </td>
                                <td class="px-5 py-1.5 text-xs text-slate-400">{{ $meta[1] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- R4 · Priority --}}
            <div class="bento overflow-hidden border-l-4 {{ $tones['rose']['spine'] }} lift-in lift-in-3">
                <div class="flex items-center gap-3 border-b border-slate-100 px-5 py-3.5">
                    <span class="grid h-8 min-w-8 place-items-center rounded-lg px-2 text-xs font-bold tracking-wider ring-1 {{ $tones['rose']['badge'] }}">R4</span>
                    <div class="min-w-0">
                        <h3 class="text-sm font-semibold text-slate-900">Priority factor</h3>
                        <p class="truncate text-xs text-slate-500">Lower value = tighter promised window.</p>
                    </div>
                </div>
                <table class="w-full">
                    <thead>
                        <tr class="bg-slate-50/70">
                            <th class="px-5 py-2 text-left {{ $thLabel }}">Priority</th>
                            <th class="px-3 py-2 text-right {{ $thLabel }}">Factor</th>
                            <th class="w-1/3 px-5 py-2 text-left {{ $thLabel }}">Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $prioRows = [
                                'standard' => ['Standard', 'Default pace'],
                                'priority' => ['Priority', 'Compressed'],
                                'critical' => ['Critical', 'Tightest window'],
                            ];
                        @endphp
                        @foreach($prioRows as $k => $meta)
                            <tr class="border-t border-slate-100 odd:bg-white even:bg-slate-50/40">
                                <td class="px-5 py-1.5 text-sm font-medium text-slate-700">{{ $meta[0] }}</td>
                                <td class="px-3 py-1.5">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <span class="select-none text-xs text-slate-300">×</span>
                                        <input type="number" step="0.01" min="0" max="10"
                                               x-model.number="form.priority['{{ $k }}']"
                                               aria-label="Priority factor · {{ $meta[0] }}"
                                               class="{{ $mul }}">
                                    </div>
                                </td>
                                <td class="px-5 py-1.5 text-xs text-slate-400">{{ $meta[1] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- R2 · Area + R3 · LOD — editable lookup curves (add/remove sheet rows). --}}
            @php
                $lookupMeta = [
                    'area' => ['R2', 'Area factor', 'Linear interpolation between breakpoints.', 'emerald', 'Area (m²)', 'lift-in-4'],
                    'lod'  => ['R3', 'LOD factor',  'Lookup by level of detail.',               'sky',     'LOD level', 'lift-in-5'],
                ];
            @endphp
            @foreach($lookupMeta as $rule => $meta)
                <div class="bento overflow-hidden border-l-4 {{ $tones[$meta[3]]['spine'] }} lift-in {{ $meta[5] }}">
                    <div class="flex items-center gap-3 border-b border-slate-100 px-5 py-3.5">
                        <span class="grid h-8 min-w-8 place-items-center rounded-lg px-2 text-xs font-bold tracking-wider ring-1 {{ $tones[$meta[3]]['badge'] }}">{{ $meta[0] }}</span>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-2">
                                <h3 class="text-sm font-semibold text-slate-900">{{ $meta[1] }}</h3>
                                <span class="inline-flex items-center gap-1 rounded bg-slate-50 px-1.5 py-0.5 text-[9px] font-medium uppercase tracking-wider text-slate-400 ring-1 ring-slate-200">
                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 17l6-6 4 4 8-8"/>
                                    </svg>
                                    curve
                                </span>
                            </div>
                            <p class="truncate text-xs text-slate-500">{{ $meta[2] }}</p>
                        </div>
                        <label class="flex items-center gap-2">
                            <span class="text-[10px] font-semibold uppercase tracking-[0.16em] text-slate-400">Baseline</span>
                            <input type="number" step="1" min="1"
                                   x-model.number="form.{{ $rule }}.baseline"
                                   aria-label="{{ $meta[1] }} baseline"
                                   class="w-20 bg-transparent rounded-md border border-transparent px-2 py-1 text-sm text-right tabular-nums font-semibold text-slate-900 transition hover:bg-slate-50 hover:border-slate-200 focus:bg-white focus:border-indigo-300 focus:ring-2 focus:ring-indigo-400/60 focus:outline-none">
                        </label>
                    </div>

                    <table class="w-full">
                        <thead>
                            <tr class="bg-slate-50/70">
                                <th class="px-5 py-2 text-left {{ $thLabel }}">{{ $meta[4] }}</th>
                                <th class="px-3 py-2 text-right {{ $thLabel }}">Factor</th>
                                <th class="w-12 px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="(row, i) in form.{{ $rule }}.lookup" :key="i">
                                <tr class="border-t border-slate-100 odd:bg-white even:bg-slate-50/40 group">
                                    <td class="px-3 py-1">
                                        <input type="number" step="1" min="0"
                                               x-model.number="row.key"
                                               aria-label="{{ $meta[4] }} breakpoint"
                                               class="{{ $cell }}">
                                    </td>
                                    <td class="px-3 py-1">
                                        <div class="flex items-center justify-end gap-1.5">
                                            <span class="select-none text-xs text-slate-300">×</span>
                                            <input type="number" step="0.01" min="0" max="20"
                                                   x-model.number="row.value"
                                                   aria-label="{{ $meta[1] }} value"
                                                   class="{{ $mul }}">
                                        </div>
                                    </td>
                                    <td class="px-3 py-1 text-center">
                                        <button type="button" @click="removeRow('{{ $rule }}', i)"
                                                :disabled="form.{{ $rule }}.lookup.length <= 2"
                                                class="grid h-7 w-7 place-items-center rounded-md text-slate-300 transition hover:bg-rose-50 hover:text-rose-500 group-hover:text-slate-400 disabled:opacity-30 disabled:hover:bg-transparent disabled:hover:text-slate-300 disabled:cursor-not-allowed"
                                                title="Remove row">
                                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                                            </svg>
                                        </button>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-slate-100">
                                <td colspan="3" class="px-3 py-2">
                                    <button type="button" @click="addRow('{{ $rule }}')"
                                            class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-semibold text-indigo-600 transition hover:bg-indigo-50">
                                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14M5 12h14"/>
                                        </svg>
                                        Add row
                                    </button>
                                    <span x-show="form.{{ $rule }}.lookup.length <= 2" x-cloak class="ml-2 text-[11px] font-medium text-amber-600">Minimum 2 — remove disabled.</span>
                                    <span x-show="form.{{ $rule }}.lookup.length > 2" class="ml-2 text-[11px] text-slate-400">≥ 2 breakpoints define the curve.</span>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endforeach
        </div>

        {{-- KPI parameters — wide spreadsheet-style row of cells. --}}
        <div class="bento overflow-hidden border-l-4 {{ $tones['violet']['spine'] }} lift-in lift-in-6">
            <div class="flex flex-wrap items-center gap-3 border-b border-slate-100 px-5 py-3.5">
                <span class="grid h-8 place-items-center rounded-lg px-2.5 text-xs font-bold tracking-wider ring-1 {{ $tones['violet']['badge'] }}">KPI</span>
                <div class="min-w-0 flex-1">
                    <h3 class="text-sm font-semibold text-slate-900">KPI parameters</h3>
                    <p class="truncate text-xs text-slate-500">Drives the engineer KPI Point (column O) and Expected h (column L).</p>
                </div>
                <code class="hidden rounded-lg bg-slate-50 px-3 py-1.5 text-[11px] text-slate-500 ring-1 ring-slate-200 lg:block">
                    KPI = Baseline × scale × [ 1 + (Area − area_baseline) ÷ area_span ] × TSR.factor × case
                </code>
            </div>
            <table class="w-full">
                <thead>
                    <tr class="bg-slate-50/70">
                        <th class="px-5 py-2 text-left {{ $thLabel }}">
                            Scale
                            <span class="ml-1.5 rounded bg-amber-100 px-1.5 py-0.5 text-[9px] font-semibold normal-case tracking-normal text-amber-700">÷ non-zero</span>
                        </th>
                        <th class="px-5 py-2 text-left {{ $thLabel }}">Fallback hours</th>
                        <th class="px-5 py-2 text-left {{ $thLabel }}">Area baseline</th>
                        <th class="px-5 py-2 text-left {{ $thLabel }}">
                            Area span
                            <span class="ml-1.5 rounded bg-amber-100 px-1.5 py-0.5 text-[9px] font-semibold normal-case tracking-normal text-amber-700">÷ non-zero</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        @php
                            $kpiCols = [
                                'scale'          => 'KPI scale',
                                'fallback_hours' => 'KPI fallback hours',
                                'area_baseline'  => 'KPI area baseline',
                                'area_span'      => 'KPI area span',
                            ];
                        @endphp
                        @foreach($kpiCols as $k => $aria)
                            <td class="border-r border-slate-100 px-3 py-2 last:border-r-0">
                                <input type="number" step="0.0001"
                                       x-model.number="form.kpi.{{ $k }}"
                                       aria-label="{{ $aria }}"
                                       class="{{ $cell }}">
                            </td>
                        @endforeach
                    </tr>
                </tbody>
            </table>
            {{-- Live preview — sanity-check the maths before the firm-wide recompute. --}}
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 border-t border-slate-100 px-5 py-2.5 text-[11px] text-slate-400">
                <span class="font-medium text-slate-500">Preview</span>
                <span>baseline 8h @ 600 m² →</span>
                <span class="rounded bg-violet-50 px-1.5 py-0.5 font-semibold tabular-nums text-violet-700">KPI <span x-text="preview.kpi"></span></span>
                <span class="rounded bg-slate-100 px-1.5 py-0.5 font-semibold tabular-nums text-slate-600">Expected <span x-text="preview.expected"></span>h</span>
                <span class="ml-auto">Scale &amp; area span are divisors — both must be non-zero.</span>
            </div>
        </div>

        {{-- Validation errors --}}
        <template x-if="errors.length">
            <div class="rounded-2xl border border-rose-300 bg-rose-50 px-4 py-3" x-cloak>
                <div class="flex items-center gap-2 text-sm font-semibold text-rose-700">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M12 3a9 9 0 100 18 9 9 0 000-18z"/>
                    </svg>
                    Couldn't save the rules
                </div>
                <ul class="mt-1.5 list-disc list-inside space-y-0.5 text-sm text-rose-600">
                    <template x-for="(e, i) in errors" :key="i"><li x-text="e"></li></template>
                </ul>
            </div>
        </template>

        {{-- Save bar --}}
        <div class="sticky bottom-4 z-10">
            <div class="flex items-center justify-end gap-4 rounded-2xl glass-strong px-4 py-3 shadow-lg">
                <p class="mr-auto hidden text-xs text-slate-500 sm:block">
                    Changes apply firm-wide the moment you save.
                </p>
                <span x-show="saved" x-cloak x-transition
                      class="inline-flex items-center gap-1.5 text-sm font-semibold text-emerald-600">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                    </svg>
                    Saved · recomputed
                </span>
                <button type="button" @click="save()" :disabled="busy"
                        class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-br from-indigo-500 via-violet-500 to-fuchsia-500 px-5 py-2.5 text-sm font-semibold text-white shadow-lg shadow-indigo-500/25 transition hover:brightness-105 disabled:opacity-60 disabled:cursor-not-allowed">
                    <svg x-show="busy" x-cloak class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.4 0 0 5.4 0 12h4z"></path>
                    </svg>
                    <span x-text="busy ? 'Recomputing…' : 'Save & recompute'"></span>
                </button>
            </div>
        </div>
    </div>

    <script>
        function rulesPage(initial) {
            return {
                form: initial,
                busy: false,
                saved: false,
                errors: [],

                csrf() {
                    return document.querySelector('meta[name=csrf-token]').content;
                },

                // Live KPI read-out (baseline 8h @ 600 m²) so admins can sanity-check
                // scale / area_span before triggering the firm-wide recompute.
                get preview() {
                    const k = this.form.kpi;
                    const baseline = 8, area = 600;
                    const scale = Number(k.scale) || 0;
                    const span  = Number(k.area_span) || 1;
                    const adj   = 1 + (area - Number(k.area_baseline)) / span;
                    const kpi   = baseline * scale * adj;
                    const expected = scale ? kpi / scale : 0;
                    return { kpi: kpi.toFixed(2), expected: expected.toFixed(2) };
                },

                addRow(rule) {
                    const lk = this.form[rule].lookup;
                    const last = lk[lk.length - 1];
                    // Infer the next breakpoint so a new row doesn't collide with an
                    // existing 0-key point and the curve stays monotonic on save.
                    const nextKey = last && Number(last.key) ? Number(last.key) + 100 : 0;
                    lk.push({ key: nextKey, value: 1 });
                },

                removeRow(rule, i) {
                    if (this.form[rule].lookup.length <= 2) return; // controller requires >= 2
                    this.form[rule].lookup.splice(i, 1);
                },

                async save() {
                    this.busy = true;
                    this.saved = false;
                    this.errors = [];

                    // Sort lookup curves ascending by key so the displayed order matches
                    // the interpolation order FactorCalculator reads.
                    ['area', 'lod'].forEach(r =>
                        this.form[r].lookup.sort((a, b) => Number(a.key) - Number(b.key))
                    );

                    try {
                        const res = await fetch('{{ route('rules.update') }}', {
                            method: 'PATCH',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': this.csrf(),
                            },
                            body: JSON.stringify(this.form),
                        });

                        if (res.status === 422) {
                            const body = await res.json().catch(() => ({}));
                            this.errors = body.errors
                                ? Object.values(body.errors).flat()
                                : [body.message || 'Validation failed.'];
                            return;
                        }
                        if (!res.ok) {
                            throw new Error('Save failed (' + res.status + ').');
                        }

                        this.saved = true;
                        // Reload so the server-hydrated "last edited" stamp and any
                        // rounding refresh, and the recomputed schedule is visible.
                        setTimeout(() => window.location.reload(), 600);
                    } catch (e) {
                        this.errors = [e.message || 'Something went wrong.'];
                    } finally {
                        this.busy = false;
                    }
                },
            };
        }
    </script>
</x-layout>
