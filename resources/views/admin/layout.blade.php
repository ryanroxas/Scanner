<!DOCTYPE html>
<html lang="en" class="h-full bg-zinc-950">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Rx Scanner')</title>
    @if (file_exists(public_path('build/manifest.json')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body class="h-full bg-zinc-950 text-zinc-200 antialiased">
<div class="flex min-h-full">
    {{-- Sidebar --}}
    <aside class="hidden w-60 shrink-0 flex-col border-r border-red-900/40 bg-black lg:flex">
        <div class="flex h-16 items-center gap-3 border-b border-red-900/40 px-5">
            <span class="font-display flex h-9 w-9 items-center justify-center rounded-lg bg-red-600 text-sm font-bold text-white shadow-[0_0_12px_rgba(220,38,38,0.6)]">Rx</span>
            <div class="leading-tight">
                <div class="font-display text-sm font-semibold tracking-wide text-zinc-100">Rx Scanner</div>
                <div class="text-[11px] text-red-500/70">Security console</div>
            </div>
        </div>
        @php
            $nav = [
                ['label' => 'Dashboard', 'route' => 'admin.dashboard', 'active' => request()->routeIs('admin.dashboard')],
                ['label' => 'Scans', 'route' => 'admin.scans.index', 'active' => request()->routeIs('admin.scans.*')],
                ['label' => 'Stores', 'route' => 'admin.stores.index', 'active' => request()->routeIs('admin.stores.*')],
            ];
        @endphp
        <nav class="flex-1 space-y-1 px-3 py-4 text-sm">
            @foreach ($nav as $item)
                <a href="{{ route($item['route']) }}"
                   class="flex items-center gap-3 rounded-lg px-3 py-2 font-medium transition
                          {{ $item['active'] ? 'bg-red-950/60 text-white ring-1 ring-inset ring-red-800/50' : 'text-zinc-400 hover:bg-zinc-900 hover:text-white' }}">
                    <span class="h-1.5 w-1.5 rounded-full {{ $item['active'] ? 'bg-red-500 shadow-[0_0_8px_rgba(239,68,68,0.8)]' : 'bg-zinc-600' }}"></span>
                    {{ $item['label'] }}
                </a>
            @endforeach
        </nav>
        <div class="border-t border-red-900/40 p-4 text-xs text-zinc-500">
            <div class="truncate text-zinc-400">{{ auth()->user()?->email }}</div>
            <form method="POST" action="{{ route('logout') }}" class="mt-2">
                @csrf
                <button type="submit" class="text-zinc-500 hover:text-red-400">Sign out →</button>
            </form>
        </div>
    </aside>

    {{-- Main --}}
    <div class="flex min-w-0 flex-1 flex-col">
        <header class="flex h-16 items-center justify-between border-b border-red-900/40 bg-zinc-900/60 px-6 backdrop-blur">
            <h1 class="font-display text-base font-semibold uppercase tracking-wide text-zinc-100">@yield('heading', 'Dashboard')</h1>
            <div class="flex items-center gap-4 text-sm">
                <span class="hidden text-zinc-500 sm:inline">{{ auth()->user()?->email }}</span>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="rounded-lg border border-red-900/50 px-3 py-1.5 font-medium text-zinc-300 hover:bg-red-950/40 hover:text-white">Sign out</button>
                </form>
            </div>
        </header>

        <main class="flex-1 px-6 py-6">
            @if (session('status'))
                <div class="mb-5 rounded-lg border border-emerald-800/50 bg-emerald-950/40 px-4 py-2.5 text-sm text-emerald-300">{{ session('status') }}</div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
</body>
</html>
