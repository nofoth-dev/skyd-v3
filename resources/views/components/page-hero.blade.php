@props([
    'eyebrow' => null,
    'title'   => '',
    'subtitle'=> null,
    'tone'    => 'indigo',
])

@php
    $accents = [
        'indigo'  => 'from-indigo-500 via-violet-500 to-fuchsia-500',
        'sky'     => 'from-sky-500 via-cyan-500 to-blue-500',
        'emerald' => 'from-emerald-500 via-teal-500 to-cyan-500',
        'amber'   => 'from-amber-500 via-orange-500 to-rose-500',
        'rose'    => 'from-rose-500 via-pink-500 to-fuchsia-500',
    ];
    $accent = $accents[$tone] ?? $accents['indigo'];
@endphp

<section class="relative overflow-hidden rounded-3xl bg-slate-950 text-white px-6 py-7 sm:px-8 lift-in">
    <div class="absolute inset-0 aurora opacity-90 pointer-events-none"></div>
    <div class="absolute -top-24 -right-12 h-72 w-72 rounded-full bg-violet-500/25 blur-3xl"></div>
    <div class="absolute -bottom-24 -left-12 h-72 w-72 rounded-full bg-indigo-500/25 blur-3xl"></div>

    <div class="relative flex flex-col md:flex-row md:items-end md:justify-between gap-4">
        <div class="min-w-0">
            @if($eyebrow)
                <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-widest text-indigo-200 mb-2">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-400 animate-pulse"></span>
                    {{ $eyebrow }}
                </div>
            @endif
            <h2 class="text-2xl sm:text-3xl font-semibold tracking-tight">{!! $title !!}</h2>
            @if($subtitle)
                <p class="mt-1 text-sm text-slate-300 max-w-xl">{{ $subtitle }}</p>
            @endif
        </div>
        @if(trim($slot))
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                {{ $slot }}
            </div>
        @endif
    </div>
</section>
