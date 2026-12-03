@extends('admin.layout')
@section('title', 'Scan #'.$scan->id)
@section('content')
    <div class="mb-4">
        <h1 class="text-xl font-semibold">Scan #{{ $scan->id }} — {{ $scan->store?->name }}</h1>
        <p class="text-sm text-gray-500">{{ $scan->status }} · {{ $scan->trigger }} · {{ $scan->started_at?->toDayDateTimeString() }}</p>
        @if ($scan->error)
            <p class="mt-1 text-sm text-red-700">{{ $scan->error }}</p>
        @endif
    </div>

    <div class="mb-4 flex flex-wrap gap-3 text-sm">
        <span class="text-gray-500">Severity:</span>
        <a href="{{ route('admin.scans.show', $scan) }}" class="{{ $severity ? 'text-blue-600 hover:underline' : 'font-semibold' }}">all</a>
        @foreach ($severities as $s)
            <a href="{{ route('admin.scans.show', ['scan' => $scan, 'severity' => $s->value]) }}"
               class="{{ $severity === $s->value ? 'font-semibold' : 'text-blue-600 hover:underline' }}">{{ $s->value }}</a>
        @endforeach
    </div>

    @forelse ($findings as $finding)
        <div class="border-b py-2">
            <span class="mr-2 inline-block w-20 text-xs font-semibold uppercase">{{ $finding->severity->value }}</span>
            <span class="font-medium">{{ $finding->title }}</span>
            <span class="ml-2 text-xs text-gray-500">{{ $finding->check_key }}</span>
        </div>
    @empty
        <p class="text-gray-500">No findings.</p>
    @endforelse
@endsection
