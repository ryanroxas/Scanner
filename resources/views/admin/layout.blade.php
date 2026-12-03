<!DOCTYPE html>
<html lang="en" class="h-full bg-gray-50">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'JROX Scanner')</title>
    @if (file_exists(public_path('build/manifest.json')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body class="h-full text-gray-900">
    <header class="border-b bg-white">
        <div class="mx-auto max-w-6xl px-4 py-4 flex items-center gap-6">
            <a href="{{ route('admin.scans.index') }}" class="font-semibold">JROX Scanner</a>
            <nav class="flex gap-4 text-sm">
                <a href="{{ route('admin.scans.index') }}" class="hover:underline">Scans</a>
                @if (Route::has('admin.stores.index'))
                    <a href="{{ route('admin.stores.index') }}" class="hover:underline">Stores</a>
                @endif
            </nav>
        </div>
    </header>
    <main class="mx-auto max-w-6xl px-4 py-6">
        @if (session('status'))
            <div class="mb-4 rounded bg-green-100 px-3 py-2 text-sm text-green-800">{{ session('status') }}</div>
        @endif
        @yield('content')
    </main>
</body>
</html>
