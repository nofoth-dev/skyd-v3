@php
    use App\Models\Payment;

    $me = auth()->user();
    abort_unless($me?->canViewPayments(), 403, 'Only admin, PM or accountant can view payments.');

    // AR aging: outstanding (non-received) instalments bucketed by how long
    // they've been past due. Buckets follow the standard accounting layout
    // — 0–30 / 31–60 / 61–90 / 91+ — plus a "not yet due" pre-bucket for
    // visibility into upcoming receivables.
    $buckets = [
        ['key' => 'future',  'label' => 'Not yet due', 'min' => null, 'max' => 0,    'tone' => 'slate'],
        ['key' => 'b0_30',   'label' => '0–30 days',   'min' => 1,    'max' => 30,   'tone' => 'amber'],
        ['key' => 'b31_60',  'label' => '31–60 days',  'min' => 31,   'max' => 60,   'tone' => 'orange'],
        ['key' => 'b61_90',  'label' => '61–90 days',  'min' => 61,   'max' => 90,   'tone' => 'rose'],
        ['key' => 'b91',     'label' => '91+ days',    'min' => 91,   'max' => null, 'tone' => 'red'],
    ];

    // Any row that still carries an outstanding balance ages: fully-unreceived
    // instalments AND partial receipts (received_at set but received_amount <
    // amount). Payment::isOverdue()/daysOverdue() short-circuit once received_at
    // is set, so we compute the age inline below from due_date vs today.
    $today = today();
    $rows = Payment::with(['project:id,name,client_id', 'project.client:id,name', 'adjustments'])
        ->whereNotNull('due_date')
        ->where(function ($q) {
            $q->whereNull('received_at')
              ->orWhereColumn('received_amount', '<', 'amount');
        })
        ->orderBy('due_date')
        ->get()
        ->map(function (Payment $p) use ($today) {
            // Outstanding mirrors Project::paymentTotals math per row:
            //   billed    = amount        − Σ discount/write_off (signedBilledDelta)
            //   received  = effectiveReceivedAmount − Σ refund   (signedReceivedDelta)
            //   outstanding = billed − received
            $billed   = (float) $p->amount;
            $received = $p->effectiveReceivedAmount();
            foreach ($p->adjustments as $a) {
                $billed   += $a->signedBilledDelta();
                $received += $a->signedReceivedDelta();
            }
            $outstanding = round($billed - $received, 2);

            // Days overdue computed inline (negative = future, positive = past)
            // so partial rows still age — daysOverdue() returns null once received.
            $days = (int) $today->copy()->startOfDay()->diffInDays($p->due_date->copy()->startOfDay(), false);
            $days = -$days; // diffInDays(due, false) is +ve when due is in future

            return [
                'id'           => $p->id,
                'project_id'   => $p->project?->id,
                'project'      => $p->project?->name,
                'client'       => $p->project?->client?->name,
                'label'        => $p->label,
                'amount'       => $outstanding,
                'currency'     => $p->currency,
                'due_date'     => $p->due_date?->format('Y-m-d'),
                'days'         => $days,
            ];
        })
        // Adjustments (discount/write_off/refund) can settle a partial row to a
        // zero/negative balance — drop those so they don't pad the buckets.
        ->filter(fn ($r) => $r['amount'] > 0.0)
        ->values();

    // Bucket by days. The mapping uses inclusive min/max bounds; null on
    // either end means "no lower bound" / "no upper bound".
    $byBucket = collect($buckets)->mapWithKeys(fn ($b) => [$b['key'] => ['rows' => [], 'total' => 0.0]]);
    foreach ($rows as $r) {
        foreach ($buckets as $b) {
            $d = $r['days'];
            $okMin = $b['min'] === null || $d >= $b['min'];
            $okMax = $b['max'] === null || $d <= $b['max'];
            if ($okMin && $okMax) {
                $byBucket[$b['key']]['rows'][] = $r;
                $byBucket[$b['key']]['total'] += $r['amount'];
                break;
            }
        }
    }

    $toneClass = [
        'slate'  => ['head' => 'bg-slate-50 text-slate-700',   'badge' => 'bg-slate-100 text-slate-700'],
        'amber'  => ['head' => 'bg-amber-50 text-amber-800',   'badge' => 'bg-amber-100 text-amber-800'],
        'orange' => ['head' => 'bg-orange-50 text-orange-800', 'badge' => 'bg-orange-100 text-orange-800'],
        'rose'   => ['head' => 'bg-rose-50 text-rose-800',     'badge' => 'bg-rose-100 text-rose-800'],
        'red'    => ['head' => 'bg-red-50 text-red-800',       'badge' => 'bg-red-100 text-red-800'],
    ];
@endphp

<x-layout heading="AR aging" subheading="Outstanding receivables bucketed by days overdue · {{ $rows->count() }} unreceived instalments">

    <div class="mb-4">
        <a href="{{ route('payments.page') }}" class="text-xs text-slate-500 hover:text-slate-700">← Back to payments</a>
    </div>

    <x-page-hero
        eyebrow="Accounts receivable"
        title='How <span class="text-gradient">old</span> is what we’re owed?'
        subtitle="Anything past its due date is overdue. Track the worst buckets here so the chase order writes itself."
        tone="rose" />

    {{-- Bucket summary tiles — bigger and clearer with a count line +
         label, so the worst bucket pops visually without scanning numbers. --}}
    @php $grandTotal = $rows->sum('amount'); @endphp
    <div class="grid grid-cols-2 md:grid-cols-5 gap-3 mt-5">
        @foreach($buckets as $b)
            @php
                $box     = $byBucket[$b['key']];
                $count   = count($box['rows']);
                $percent = $grandTotal > 0 ? (int) round(($box['total'] / $grandTotal) * 100) : 0;
            @endphp
            <div class="rounded-2xl border px-4 py-4 shadow-sm {{ $toneClass[$b['tone']]['head'] }}">
                <div class="flex items-center justify-between">
                    <div class="text-[10px] uppercase tracking-widest font-semibold">{{ $b['label'] }}</div>
                    <span class="text-[10px] tabular-nums opacity-70">{{ $percent }}%</span>
                </div>
                <div class="text-xl font-bold tabular-nums mt-2">{{ number_format($box['total'], 2) }} <span class="text-xs font-normal opacity-70">OMR</span></div>
                <div class="text-[11px] mt-0.5 opacity-70">{{ $count }} instalment{{ $count === 1 ? '' : 's' }}</div>
            </div>
        @endforeach
    </div>

    {{-- Per-bucket lists — replaced the table with one card per
         instalment so each row breathes and the client/project link
         is the first thing your eye lands on. --}}
    <div class="mt-6 space-y-5">
        @foreach($buckets as $b)
            @php $box = $byBucket[$b['key']]; @endphp
            @if(! empty($box['rows']))
                <section class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                    <header class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <span class="text-[10px] uppercase tracking-widest font-semibold px-2 py-0.5 rounded-full {{ $toneClass[$b['tone']]['badge'] }}">{{ $b['label'] }}</span>
                            <span class="text-sm font-semibold text-slate-700">{{ count($box['rows']) }} instalment{{ count($box['rows']) === 1 ? '' : 's' }}</span>
                        </div>
                        <span class="text-sm font-semibold tabular-nums text-slate-700">Σ {{ number_format($box['total'], 2) }} <span class="text-xs text-slate-400">OMR</span></span>
                    </header>
                    <div class="p-4 space-y-2.5">
                        @foreach($box['rows'] as $r)
                            @php
                                $isOverdue = $r['days'] > 0;
                                $accent    = match(true) {
                                    $r['days'] >= 91 => 'bg-red-500',
                                    $r['days'] >= 61 => 'bg-rose-500',
                                    $r['days'] >= 31 => 'bg-orange-500',
                                    $r['days'] >= 1  => 'bg-amber-500',
                                    default          => 'bg-slate-400',
                                };
                            @endphp
                            <article class="rounded-2xl border border-slate-200 overflow-hidden hover:border-slate-300 hover:shadow-sm transition flex items-stretch bg-white">
                                <div class="w-1.5 shrink-0 {{ $accent }}"></div>
                                <div class="flex-1 p-3.5 flex items-start gap-4 flex-wrap">
                                    <div class="flex-1 min-w-0">
                                        <a href="{{ route('projects.detail', $r['project_id']) }}"
                                           class="text-sm font-semibold text-indigo-700 hover:underline">{{ $r['project'] ?? '—' }}</a>
                                        <div class="text-xs text-slate-500 mt-0.5">
                                            <span>{{ $r['client'] ?? '—' }}</span>
                                            <span class="text-slate-300 mx-1.5">·</span>
                                            <span class="font-medium text-slate-700">{{ $r['label'] }}</span>
                                        </div>
                                        <div class="text-[11px] text-slate-400 mt-1 flex items-center gap-1.5">
                                            <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                            Due {{ $r['due_date'] }}
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-4 shrink-0">
                                        <div class="text-right">
                                            <div class="text-[10px] uppercase tracking-widest text-slate-500">Overdue by</div>
                                            <div class="text-sm font-bold tabular-nums {{ $isOverdue ? 'text-rose-700' : 'text-slate-500' }}">
                                                {{ $isOverdue ? '+' . $r['days'] : $r['days'] }} <span class="text-[10px] font-normal opacity-70">day{{ abs($r['days']) === 1 ? '' : 's' }}</span>
                                            </div>
                                        </div>
                                        <div class="text-right">
                                            <div class="text-[10px] uppercase tracking-widest text-slate-500">Outstanding</div>
                                            <div class="text-sm font-bold tabular-nums text-slate-800">
                                                {{ number_format($r['amount'], 2) }} <span class="text-[10px] font-normal text-slate-400">{{ $r['currency'] }}</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif
        @endforeach

        @if($rows->isEmpty())
            <div class="bg-white rounded-3xl border border-dashed border-slate-300 p-12 text-center">
                <svg class="h-12 w-12 mx-auto mb-3 text-emerald-300" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <div class="text-sm font-semibold text-slate-700">No outstanding instalments.</div>
                <div class="text-xs text-slate-400 mt-1">Every payment with a due date has been received.</div>
            </div>
        @endif
    </div>
</x-layout>
