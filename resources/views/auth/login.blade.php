<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · Rx Scanner</title>
    @if (file_exists(public_path('build/manifest.json')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body class="h-full bg-zinc-950 text-zinc-100 antialiased">
    <div class="relative flex min-h-full flex-col justify-center px-6 py-16">
        {{-- subtle red glow --}}
        <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_top,rgba(220,38,38,0.12),transparent_55%)]"></div>
        <div class="relative mx-auto w-full max-w-sm">
            <div class="mb-8 flex items-center gap-3">
                <span class="font-display flex h-10 w-10 items-center justify-center rounded-lg bg-red-600 text-lg font-bold text-white shadow-[0_0_16px_rgba(220,38,38,0.7)]">Rx</span>
                <div>
                    <div class="font-display text-sm font-semibold tracking-wide text-white">Rx Scanner</div>
                    <div class="text-xs text-red-500/70">Store security console</div>
                </div>
            </div>

            <div class="rounded-2xl border border-red-900/40 bg-zinc-900/70 p-8 shadow-2xl shadow-red-950/30">
                <h1 class="font-display text-xl font-semibold uppercase tracking-wide text-white">Sign in</h1>
                <p class="mt-1 text-sm text-zinc-400">Enter your operator credentials to continue.</p>

                @if ($errors->any())
                    <div class="mt-5 rounded-lg border border-red-800/60 bg-red-950/50 px-3 py-2 text-sm text-red-300">
                        {{ $errors->first() }}
                    </div>
                @endif

                <form method="POST" action="{{ route('login.attempt') }}" class="mt-6 space-y-4">
                    @csrf
                    <div>
                        <label for="email" class="block text-sm font-medium text-zinc-300">Email</label>
                        <input id="email" name="email" type="email" required autofocus value="{{ old('email') }}"
                               class="mt-1 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white placeholder-zinc-600 focus:border-red-500 focus:ring-2 focus:ring-red-500/40"
                               placeholder="operator@scanner.local">
                    </div>
                    <div>
                        <label for="password" class="block text-sm font-medium text-zinc-300">Password</label>
                        <input id="password" name="password" type="password" required
                               class="mt-1 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white placeholder-zinc-600 focus:border-red-500 focus:ring-2 focus:ring-red-500/40"
                               placeholder="••••••••••••">
                    </div>
                    <label class="flex items-center gap-2 text-sm text-zinc-400">
                        <input type="checkbox" name="remember" value="1" class="rounded border-zinc-600 bg-zinc-950 text-red-600 focus:ring-red-500/40">
                        Keep me signed in
                    </label>
                    <button type="submit"
                            class="flex w-full justify-center rounded-lg bg-red-600 px-3 py-2.5 text-sm font-semibold text-white shadow-[0_0_16px_rgba(220,38,38,0.5)] hover:bg-red-500 focus:outline-none focus:ring-2 focus:ring-red-500/60">
                        Sign in
                    </button>
                </form>
            </div>

            <p class="relative mt-6 text-center text-xs text-zinc-600">Protected console · all access is logged</p>
        </div>
    </div>
</body>
</html>
