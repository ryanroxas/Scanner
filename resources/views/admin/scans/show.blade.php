@extends('admin.layout')
@section('title', 'Scan '.$scan->public_id)
@section('heading', 'Scan '.$scan->public_id)
@section('content')
    <div class="mb-5 rounded-xl border border-red-900/30 bg-zinc-900 p-5 shadow-sm shadow-black/40">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="font-display text-lg font-semibold tracking-wide text-zinc-100">{{ $scan->site?->name ?? 'Unknown site' }}</h2>
                <p class="mt-1 text-sm text-zinc-500">
                    <span class="capitalize">{{ $scan->status }}</span>
                    · {{ $scan->trigger }}
                    · {{ $scan->started_at?->toDayDateTimeString() ?? 'not started' }}
                </p>
                @if ($scan->error)
                    <p class="mt-2 rounded-lg bg-red-950/50 px-3 py-2 text-sm text-red-300">{{ $scan->error }}</p>
                @endif
            </div>
            <div class="flex items-center gap-3">
                <a href="{{ route('admin.scans.report', $scan) }}" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-semibold text-white shadow-[0_0_14px_rgba(220,38,38,0.4)] hover:bg-red-500">View report</a>
                <a href="{{ route('admin.scans.index') }}" class="text-sm font-medium text-red-400 hover:text-red-300">← All scans</a>
                <form method="POST" action="{{ route('admin.scans.destroy', $scan) }}"
                      onsubmit="return confirm('Delete scan {{ $scan->public_id }} and its findings? This cannot be undone.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rounded-lg border border-red-900/50 px-3 py-1.5 text-sm font-medium text-zinc-300 hover:bg-red-950/40 hover:text-red-300">Delete scan</button>
                </form>
            </div>
        </div>
    </div>

    {{-- Severity filter --}}
    <div class="mb-4 flex flex-wrap items-center gap-2 text-sm">
        <span class="text-zinc-500">Filter:</span>
        <a href="{{ route('admin.scans.show', $scan) }}"
           class="rounded-full px-3 py-1 {{ $severity ? 'text-zinc-400 hover:bg-zinc-800' : 'bg-red-600 text-white' }}">All</a>
        @foreach ($severities as $s)
            <a href="{{ route('admin.scans.show', ['scan' => $scan, 'severity' => $s->value]) }}"
               class="rounded-full px-3 py-1 capitalize {{ $severity === $s->value ? 'bg-red-600 text-white' : 'text-zinc-400 hover:bg-zinc-800' }}">{{ $s->value }}</a>
        @endforeach
    </div>

    <div class="space-y-3">
        @forelse ($findings as $finding)
            @include('admin.scans._finding', ['finding' => $finding])
        @empty
            <div class="rounded-xl border border-dashed border-zinc-700 bg-zinc-900 p-10 text-center">
                <p class="text-sm font-medium text-zinc-300">No findings for {{ $scan->site?->name ?? 'this site' }}</p>
                <p class="mt-1 text-sm text-zinc-500">
                    {{ $severity ? 'No findings at this severity. Clear the filter to see all.' : 'This scan reported a clean result.' }}
                </p>
            </div>
        @endforelse
    </div>
@endsection
