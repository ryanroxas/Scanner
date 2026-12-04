<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-100">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Rx Scanner')</title>
    @if (file_exists(public_path('build/manifest.json')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body class="h-full text-slate-800 antialiased">
<div class="flex min-h-full">
    {{-- Sidebar --}}
    <aside class="hidden w-60 shrink-0 flex-col bg-slate-900 lg:flex">
        <div class="flex h-16 items-center gap-3 border-b border-slate-800 px-5">
            <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-indigo-600 text-sm font-bold text-white">Rx</span>
            <div class="leading-tight">
                <div class="text-sm font-semibold text-white">Rx Scanner</div>
                <div class="text-[11px] text-slate-400">Security console</div>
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
                          {{ $item['active'] ? 'bg-slate-800 text-white' : 'text-slate-300 hover:bg-slate-800/60 hover:text-white' }}">
                    <span class="h-1.5 w-1.5 rounded-full {{ $item['active'] ? 'bg-indigo-400' : 'bg-slate-600' }}"></span>
                    {{ $item['label'] }}
                </a>
            @endforeach
        </nav>
        <div class="border-t border-slate-800 p-4 text-xs text-slate-400">
            <div class="truncate text-slate-300">{{ auth()->user()?->email }}</div>
            <form method="POST" action="{{ route('logout') }}" class="mt-2">
                @csrf
                <button type="submit" class="text-slate-400 hover:text-white">Sign out →</button>
            </form>
        </div>
    </aside>

    {{-- Main --}}
    <div class="flex min-w-0 flex-1 flex-col">
        <header class="flex h-16 items-center justify-between border-b border-slate-200 bg-white px-6">
            <h1 class="text-base font-semibold text-slate-900">@yield('heading', 'Dashboard')</h1>
            <div class="flex items-center gap-4 text-sm">
                <span class="hidden text-slate-500 sm:inline">{{ auth()->user()?->email }}</span>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="rounded-lg border border-slate-200 px-3 py-1.5 font-medium text-slate-600 hover:bg-slate-50">Sign out</button>
                </form>
            </div>
        </header>

        <main class="flex-1 px-6 py-6">
            @if (session('status'))
                <div class="mb-5 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">{{ session('status') }}</div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
</body>
</html>
