@php
    // Pre-auth page — strictly no data leakage. Any aggregate that could
    // tip off a competitor (project count, employee headcount, even
    // sample task names) is deliberately absent. Only decoration and
    // the firm's brand surface.

    // Time-of-day greeting based on Muscat local time (the firm's HQ).
    $hour = (int) now()->setTimezone('Asia/Muscat')->format('G');
    $greeting = $hour < 5  ? 'Working late'
              : ($hour < 12 ? 'Good morning'
              : ($hour < 18 ? 'Good afternoon' : 'Good evening'));
@endphp
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Sign in · SkyD</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full font-sans text-slate-100 antialiased bg-slate-950 relative overflow-x-hidden">

    {{-- ========== Animated backdrop stack ==========
         All decorative, pointer-events off so the form is fully interactive
         above it. Layers, back→front: aurora · 3 orbs · conic mesh ·
         particle field · grain. --}}
    <div class="fixed inset-0 aurora-anim opacity-90 pointer-events-none"></div>

    <div class="fixed -top-32 -left-20 h-[28rem] w-[28rem] rounded-full bg-indigo-500/35 blur-3xl float-y pointer-events-none"></div>
    <div class="fixed top-1/3 -right-32 h-[32rem] w-[32rem] rounded-full bg-violet-500/35 blur-3xl float-y pointer-events-none" style="animation-delay:-3s"></div>
    <div class="fixed -bottom-32 left-1/3 h-[26rem] w-[26rem] rounded-full bg-fuchsia-500/30 blur-3xl float-y pointer-events-none" style="animation-delay:-6s"></div>

    <div class="fixed top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 h-[44rem] w-[44rem] rounded-full mesh-conic opacity-50 pointer-events-none"></div>

    {{-- Particle field: 24 dots, each with randomized starting position
         + animation-delay so the field never pulses in sync. --}}
    <div class="fixed inset-0 pointer-events-none overflow-hidden" aria-hidden="true">
        @for($i = 0; $i < 24; $i++)
            @php
                $left = mt_rand(0, 100);
                $top  = mt_rand(20, 100);
                $delay = mt_rand(-14, 0);
                $scale = mt_rand(80, 140) / 100;
            @endphp
            <span class="particle"
                  style="left: {{ $left }}%; top: {{ $top }}%; animation-delay: {{ $delay }}s; transform: scale({{ $scale }});"></span>
        @endfor
    </div>

    <div class="grain pointer-events-none"></div>

    {{-- ========== Two-column layout ==========
         Mobile: form full-bleed, centred. lg+: 50/50 split with brand left,
         form right. --}}
    <main class="relative min-h-screen grid lg:grid-cols-2">

        {{-- ============================================================
             LEFT — branding column. Hidden on mobile so the form gets
             full attention on small screens.
             ============================================================ --}}
        <section class="hidden lg:flex flex-col px-12 xl:px-20 py-12 xl:py-14 relative overflow-hidden">

            {{-- Logo lockup --}}
            <div class="flex items-center gap-3.5 lift-in">
                <div class="relative h-12 w-12 rounded-2xl bg-gradient-to-br from-indigo-400 via-violet-500 to-fuchsia-500 flex items-center justify-center text-white font-bold text-xl shadow-xl shadow-violet-500/40">
                    S
                    <span class="absolute -bottom-1 -right-1 h-3 w-3 rounded-full bg-emerald-400 ring-2 ring-slate-950"></span>
                </div>
                <div>
                    <div class="text-lg font-semibold tracking-tight text-white leading-none">SkyD</div>
                    <div class="mt-1 text-[11px] uppercase tracking-[0.2em] text-slate-400">Engineering console</div>
                </div>
            </div>

            {{-- Headline cluster — vertically centred between logo and footer --}}
            <div class="flex-1 flex flex-col justify-center max-w-xl">

                {{-- Live chip --}}
                <div class="inline-flex self-start items-center gap-2 text-[11px] uppercase tracking-[0.2em] text-indigo-200/80 px-3 py-1 rounded-full bg-white/5 border border-white/10 lift-in lift-in-1">
                    <span class="relative flex h-2 w-2">
                        <span class="absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-70 ring-pulse"></span>
                        <span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-300"></span>
                    </span>
                    Live · {{ now()->setTimezone('Asia/Muscat')->format('l, d M Y') }}
                </div>

                {{-- Cycling-word headline — fade-out → swap → fade-in pattern.
                     `out` flag drives Tailwind transition classes; the keyframe
                     route fails because Alpine's `:key` is a no-op on a span. --}}
                <h2 class="mt-7 text-4xl xl:text-5xl font-semibold tracking-tight leading-[1.05] lift-in lift-in-2">
                    Every
                    <span class="relative inline-block align-baseline min-w-[5.5ch]"
                          x-data="{
                              words: ['task', 'project', 'engineer', 'KPI'],
                              idx: 0,
                              out: false,
                              init() {
                                  setInterval(() => {
                                      this.out = true;
                                      setTimeout(() => {
                                          this.idx = (this.idx + 1) % this.words.length;
                                          this.out = false;
                                      }, 320);
                                  }, 2800);
                              },
                          }">
                        <span class="inline-block text-gradient transition-all duration-300 ease-out"
                              :class="out ? 'opacity-0 -translate-y-2' : 'opacity-100 translate-y-0'"
                              x-text="words[idx]"></span>
                    </span>,
                    <br>
                    in one place.
                </h2>

                <p class="mt-6 text-base text-slate-300/90 max-w-md leading-relaxed lift-in lift-in-3">
                    {{ $greeting }}. Sign in to pick up where you left off —
                    your queue, approvals, and live KPI are waiting.
                </p>

                {{-- Feature highlights — three small cards, no data, just
                     surfaces the firm shows post-login. Each has its own
                     lift-in delay for a staggered entrance. --}}
                <div class="mt-12 grid grid-cols-3 gap-3 max-w-lg">
                    @php
                        $tiles = [
                            ['delay'=>4, 'label'=>'Live queue',  'note'=>'Tasks in priority order',
                             'path'=>'M4 6h16M4 12h10M4 18h7'],
                            ['delay'=>5, 'label'=>'Approvals',   'note'=>'One-click case decisions',
                             'path'=>'M5 13l4 4L19 7'],
                            ['delay'=>6, 'label'=>'Live KPI',    'note'=>'Engineer score per task',
                             'path'=>'M3 17l6-6 4 4 7-8M14 7h7v7'],
                        ];
                    @endphp
                    @foreach($tiles as $t)
                        <div class="group rounded-2xl border border-white/10 bg-white/[0.04] hover:bg-white/[0.07] hover:border-white/20 p-4 transition lift-in lift-in-{{ $t['delay'] }}">
                            <div class="h-9 w-9 rounded-xl bg-gradient-to-br from-indigo-500/30 to-fuchsia-500/30 border border-white/10 flex items-center justify-center group-hover:scale-105 transition-transform">
                                <svg class="h-4 w-4 text-indigo-200" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="{{ $t['path'] }}"/>
                                </svg>
                            </div>
                            <div class="mt-3 text-sm font-medium text-white tracking-tight">{{ $t['label'] }}</div>
                            <div class="mt-1 text-[11px] text-slate-400 leading-snug">{{ $t['note'] }}</div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Bottom row: copyright + Muscat clock --}}
            <div class="flex items-center justify-between text-xs text-slate-500 lift-in lift-in-5">
                <span>© {{ now()->format('Y') }} SkyD</span>
                <span class="inline-flex items-center gap-1.5 tabular-nums">
                    <span class="h-1 w-1 rounded-full bg-slate-500"></span>
                    v3 · Muscat · {{ now()->setTimezone('Asia/Muscat')->format('H:i') }}
                </span>
            </div>
        </section>

        {{-- ============================================================
             RIGHT — sign-in form. Centred on its column at all sizes.
             ============================================================ --}}
        <section class="flex flex-col items-center justify-center px-6 py-10 sm:px-10 sm:py-12 relative">

            {{-- Mobile-only top bar (marketing column hides on small screens) --}}
            <div class="lg:hidden w-full max-w-md flex items-center gap-3 mb-8 lift-in">
                <div class="relative h-11 w-11 rounded-2xl bg-gradient-to-br from-indigo-400 via-violet-500 to-fuchsia-500 flex items-center justify-center text-white font-bold text-lg shadow-xl shadow-violet-500/40">
                    S
                    <span class="absolute -bottom-1 -right-1 h-3 w-3 rounded-full bg-emerald-400 ring-2 ring-slate-950"></span>
                </div>
                <div>
                    <div class="text-base font-semibold tracking-tight leading-none">SkyD</div>
                    <div class="mt-1 text-[10px] uppercase tracking-[0.2em] text-slate-400">Engineering console</div>
                </div>
            </div>

            <div class="w-full max-w-md">

                {{-- Form heading --}}
                <div class="mb-7 lift-in lift-in-1">
                    <h1 class="text-3xl sm:text-[2rem] font-semibold tracking-tight text-white leading-tight">
                        {{ $greeting }}
                    </h1>
                    <p class="mt-2 text-sm text-slate-400">Sign in to continue to your SkyD console.</p>
                </div>

                {{-- The card with cursor-tracking spotlight. The .spotlight
                     + .spotlight-always classes paint a radial gradient
                     that follows the mouse — Alpine writes live coords
                     into --mx / --my on every mousemove. --}}
                <form action="{{ route('login') }}" method="POST"
                      x-data="{
                          mx: '50%', my: '50%',
                          capsLock: false,
                          submitting: false,
                          onSubmit() {
                              if (this.submitting) return false;
                              this.submitting = true;
                              return true;
                          },
                      }"
                      @submit="return onSubmit()"
                      @mousemove="
                          const r = $el.getBoundingClientRect();
                          mx = ($event.clientX - r.left) + 'px';
                          my = ($event.clientY - r.top)  + 'px';
                      "
                      :style="`--mx: ${mx}; --my: ${my}`"
                      class="lift-in lift-in-2 glass-strong spotlight spotlight-always relative rounded-3xl border border-white/10 shadow-2xl shadow-black/40 p-8 sm:p-9 space-y-6 overflow-hidden">

                    {{-- Top-edge hairline highlight — glass-shelf feel. --}}
                    <div class="absolute top-0 left-8 right-8 h-px bg-gradient-to-r from-transparent via-white/30 to-transparent pointer-events-none"></div>

                    @csrf

                    @if($errors->any())
                        <div class="text-sm text-rose-100 bg-rose-500/15 border border-rose-400/30 rounded-xl px-3.5 py-3 flex items-start gap-2.5">
                            <svg class="h-4 w-4 mt-0.5 text-rose-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M12 21a9 9 0 110-18 9 9 0 010 18z"/></svg>
                            <span class="leading-snug">{{ $errors->first() }}</span>
                        </div>
                    @endif

                    {{-- Email --}}
                    <label class="block">
                        <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300/90 mb-2 block">Email address</span>
                        <div class="relative">
                            <span class="absolute inset-y-0 left-3.5 flex items-center text-slate-400 pointer-events-none">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l9 6 9-6M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                            </span>
                            <input type="email" name="email" required autofocus autocomplete="email"
                                   value="{{ old('email') }}"
                                   placeholder="you@skyd.om"
                                   class="w-full text-sm bg-white/95 text-slate-900 placeholder-slate-400 border-0 rounded-xl pl-11 pr-3.5 py-3 focus:bg-white focus:ring-2 focus:ring-indigo-400 outline-none transition">
                        </div>
                    </label>

                    {{-- Password with show/hide + Caps Lock detector.
                         getModifierState fires on keydown/keyup so the Caps
                         Lock pill appears the moment they hit upper case. --}}
                    <label class="block" x-data="{ show: false }">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300/90">Password</span>
                            <span x-show="capsLock" x-cloak
                                  x-transition.opacity
                                  class="text-[10px] uppercase tracking-wide text-amber-300 bg-amber-500/15 border border-amber-400/30 rounded-full px-2 py-0.5 flex items-center gap-1">
                                <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 15h14M12 4l-7 7h4v4h6v-4h4l-7-7z"/></svg>
                                Caps lock on
                            </span>
                        </div>
                        <div class="relative">
                            <span class="absolute inset-y-0 left-3.5 flex items-center text-slate-400 pointer-events-none">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 11c1.657 0 3-1.343 3-3V6a3 3 0 10-6 0v2c0 1.657 1.343 3 3 3zm-7 4a2 2 0 012-2h10a2 2 0 012 2v5a2 2 0 01-2 2H7a2 2 0 01-2-2v-5z"/></svg>
                            </span>
                            <input :type="show ? 'text' : 'password'" name="password" required autocomplete="current-password"
                                   placeholder="••••••••"
                                   @keydown="capsLock = $event.getModifierState && $event.getModifierState('CapsLock')"
                                   @keyup="capsLock = $event.getModifierState && $event.getModifierState('CapsLock')"
                                   class="w-full text-sm bg-white/95 text-slate-900 placeholder-slate-400 border-0 rounded-xl pl-11 pr-11 py-3 focus:bg-white focus:ring-2 focus:ring-indigo-400 outline-none transition">
                            <button type="button" @click="show = !show"
                                    class="absolute inset-y-0 right-2 flex items-center text-slate-400 hover:text-slate-600 px-1.5 rounded"
                                    :title="show ? 'Hide password' : 'Show password'"
                                    :aria-label="show ? 'Hide password' : 'Show password'">
                                <svg x-show="!show" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z M2.46 12C3.73 7.94 7.52 5 12 5c4.48 0 8.27 2.94 9.54 7-1.27 4.06-5.06 7-9.54 7-4.48 0-8.27-2.94-9.54-7z"/></svg>
                                <svg x-show="show" x-cloak class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.48 0-8.27-2.94-9.54-7a9.97 9.97 0 011.563-3.029m5.858.908A3 3 0 0112 9a3 3 0 013 3 3 3 0 01-.879 2.121M3 3l18 18"/></svg>
                            </button>
                        </div>
                    </label>

                    {{-- Remember --}}
                    <label class="flex items-center gap-2.5 text-xs text-slate-300 cursor-pointer select-none">
                        <input type="checkbox" name="remember"
                               class="h-4 w-4 rounded border-slate-400 bg-white/90 text-indigo-500 focus:ring-2 focus:ring-indigo-400 focus:ring-offset-0">
                        Remember me on this device
                    </label>

                    {{-- Submit with loading state. Disabled once submitting=true
                         (set by onSubmit before the form actually posts) so a
                         double-click can't fire two requests. --}}
                    <button type="submit"
                            :disabled="submitting"
                            class="group relative w-full text-sm font-semibold text-white rounded-xl py-3 overflow-hidden transition shadow-lg shadow-violet-500/30 hover:shadow-violet-500/50 hover:scale-[1.01] active:scale-100 disabled:opacity-80 disabled:cursor-wait disabled:hover:scale-100">
                        <span class="absolute inset-0 bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500"></span>
                        <span class="absolute inset-0 bg-gradient-to-r from-fuchsia-500 via-violet-500 to-indigo-500 opacity-0 group-hover:opacity-100 transition-opacity duration-500"></span>
                        <span class="relative flex items-center justify-center gap-2">
                            <svg x-show="submitting" x-cloak class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                            <span x-text="submitting ? 'Signing in…' : 'Sign in'"></span>
                            <svg x-show="!submitting" class="h-4 w-4 transition-transform group-hover:translate-x-0.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                        </span>
                    </button>
                </form>

                {{-- Footer hints --}}
                <div class="mt-7 flex flex-col items-center gap-2.5 lift-in lift-in-3">
                    <div class="flex items-center gap-2 text-xs text-slate-400">
                        <svg class="h-3.5 w-3.5 text-slate-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        Seeded accounts use password
                        <code class="px-1.5 py-0.5 bg-white/10 text-indigo-200 rounded font-mono text-[11px]">password</code>
                    </div>
                    <div class="flex items-center gap-1.5 text-[10px] text-slate-500">
                        <kbd class="px-1.5 py-0.5 rounded bg-white/5 border border-white/10 text-slate-300 font-mono">Tab</kbd>
                        to move
                        <span class="text-slate-700">·</span>
                        <kbd class="px-1.5 py-0.5 rounded bg-white/5 border border-white/10 text-slate-300 font-mono">↵</kbd>
                        to sign in
                    </div>
                </div>
            </div>
        </section>
    </main>

</body>
</html>
