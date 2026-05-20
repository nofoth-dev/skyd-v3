<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Sign in · SkyD</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full font-sans text-slate-800 antialiased bg-slate-950 relative overflow-x-hidden">
    {{-- Background aurora --}}
    <div class="absolute inset-0 aurora opacity-90 pointer-events-none"></div>
    <div class="absolute top-1/4 -left-32 h-96 w-96 rounded-full bg-indigo-500/30 blur-3xl pointer-events-none"></div>
    <div class="absolute bottom-1/4 -right-32 h-96 w-96 rounded-full bg-violet-500/30 blur-3xl pointer-events-none"></div>

    <div class="relative min-h-screen flex flex-col items-center justify-center p-6">
        <div class="w-full max-w-md">
            <div class="flex flex-col items-center mb-8">
                <div class="h-14 w-14 rounded-2xl bg-gradient-to-br from-indigo-400 via-violet-500 to-fuchsia-500 flex items-center justify-center text-white font-bold text-2xl shadow-xl shadow-violet-500/40 lift-in">S</div>
                <h1 class="mt-5 text-3xl font-semibold tracking-tight text-white lift-in lift-in-1">Welcome back</h1>
                <p class="mt-1.5 text-sm text-slate-400 lift-in lift-in-2">Sign in to your SkyD console</p>
            </div>

            <form action="{{ route('login') }}" method="POST"
                  class="lift-in lift-in-3 glass rounded-2xl border border-white/10 shadow-2xl p-6 space-y-4">
                @csrf

                @if($errors->any())
                    <div class="text-sm text-rose-100 bg-rose-500/20 border border-rose-400/30 rounded-lg px-3 py-2">
                        {{ $errors->first() }}
                    </div>
                @endif

                <div>
                    <label class="text-xs font-medium text-slate-600">Email</label>
                    <input type="email" name="email" required autofocus
                           value="{{ old('email') }}"
                           class="mt-1 w-full text-sm bg-white/90 border-0 rounded-xl px-3 py-2.5 focus:bg-white focus:ring-2 focus:ring-indigo-500 transition">
                </div>

                <div>
                    <label class="text-xs font-medium text-slate-600">Password</label>
                    <input type="password" name="password" required
                           class="mt-1 w-full text-sm bg-white/90 border-0 rounded-xl px-3 py-2.5 focus:bg-white focus:ring-2 focus:ring-indigo-500 transition">
                </div>

                <label class="flex items-center gap-2 text-xs text-slate-600">
                    <input type="checkbox" name="remember" class="rounded border-slate-300 text-indigo-500 focus:ring-indigo-400">
                    Remember me
                </label>

                <button type="submit"
                        class="w-full text-sm font-semibold text-white bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500 hover:scale-[1.02] active:scale-100 rounded-xl py-2.5 transition shadow-lg shadow-violet-500/30">
                    Sign in
                </button>
            </form>

            <div class="mt-6 text-center text-xs text-slate-400 lift-in lift-in-4">
                Seeded accounts use password <code class="px-1.5 py-0.5 bg-white/10 text-slate-300 rounded">password</code>
            </div>
        </div>
    </div>
</body>
</html>
