<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · JROX Scanner</title>
    @if (file_exists(public_path('build/manifest.json')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body class="h-full bg-slate-950 text-slate-100 antialiased">
    <div class="flex min-h-full flex-col justify-center px-6 py-16">
        <div class="mx-auto w-full max-w-sm">
            <div class="mb-8 flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-indigo-600 text-lg font-bold text-white">JR</span>
                <div>
                    <div class="text-sm font-semibold tracking-tight text-white">JROX Scanner</div>
                    <div class="text-xs text-slate-400">Store security console</div>
                </div>
            </div>

            <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-8 shadow-2xl">
                <h1 class="text-xl font-semibold text-white">Sign in</h1>
                <p class="mt-1 text-sm text-slate-400">Enter your operator credentials to continue.</p>

                @if ($errors->any())
                    <div class="mt-5 rounded-lg border border-rose-900/60 bg-rose-950/50 px-3 py-2 text-sm text-rose-300">
                        {{ $errors->first() }}
                    </div>
                @endif

                <form method="POST" action="{{ route('login.attempt') }}" class="mt-6 space-y-4">
                    @csrf
                    <div>
                        <label for="email" class="block text-sm font-medium text-slate-300">Email</label>
                        <input id="email" name="email" type="email" required autofocus value="{{ old('email') }}"
                               class="mt-1 block w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white placeholder-slate-500 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/40"
                               placeholder="operator@scanner.local">
                    </div>
                    <div>
                        <label for="password" class="block text-sm font-medium text-slate-300">Password</label>
                        <input id="password" name="password" type="password" required
                               class="mt-1 block w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white placeholder-slate-500 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/40"
                               placeholder="••••••••••••">
                    </div>
                    <label class="flex items-center gap-2 text-sm text-slate-400">
                        <input type="checkbox" name="remember" value="1" class="rounded border-slate-600 bg-slate-950 text-indigo-600 focus:ring-indigo-500/40">
                        Keep me signed in
                    </label>
                    <button type="submit"
                            class="flex w-full justify-center rounded-lg bg-indigo-600 px-3 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/60">
                        Sign in
                    </button>
                </form>
            </div>

            <p class="mt-6 text-center text-xs text-slate-500">Protected console · all access is logged</p>
        </div>
    </div>
</body>
</html>
