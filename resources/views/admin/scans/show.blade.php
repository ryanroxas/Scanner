@extends('admin.layout')
@section('title', 'Scan #'.$scan->id)
@section('heading', 'Scan #'.$scan->id)
@section('content')
    <div class="mb-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold text-slate-900">{{ $scan->store?->name ?? 'Unknown store' }}</h2>
                <p class="mt-1 text-sm text-slate-500">
                    <span class="capitalize">{{ $scan->status }}</span>
                    · {{ $scan->trigger }}
                    · {{ $scan->started_at?->toDayDateTimeString() ?? 'not started' }}
                </p>
                @if ($scan->error)
                    <p class="mt-2 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ $scan->error }}</p>
                @endif
            </div>
            <a href="{{ route('admin.scans.index') }}" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">← All scans</a>
        </div>
    </div>

    {{-- Severity filter --}}
    <div class="mb-4 flex flex-wrap items-center gap-2 text-sm">
        <span class="text-slate-500">Filter:</span>
        <a href="{{ route('admin.scans.show', $scan) }}"
           class="rounded-full px-3 py-1 {{ $severity ? 'text-slate-600 hover:bg-slate-100' : 'bg-slate-900 text-white' }}">All</a>
        @foreach ($severities as $s)
            <a href="{{ route('admin.scans.show', ['scan' => $scan, 'severity' => $s->value]) }}"
               class="rounded-full px-3 py-1 capitalize {{ $severity === $s->value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">{{ $s->value }}</a>
        @endforeach
    </div>

    <div class="space-y-3">
        @forelse ($findings as $finding)
            @php $refs = \App\Scanner\Reporting\References::forFinding($finding); @endphp
            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="flex items-start gap-3">
                    <x-severity-badge :severity="$finding->severity" class="mt-0.5 shrink-0" />
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium text-slate-900">{{ $finding->title }}</span>
                            <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-500">{{ $finding->check_key }}</span>
                        </div>
                        <p class="mt-1.5 text-sm text-slate-600">{{ \App\Scanner\Reporting\Remediation::forFinding($finding) }}</p>

                        @if (!empty($refs))
                            <div class="mt-2.5 flex flex-wrap gap-2">
                                @foreach ($refs as $ref)
                                    @php $isCve = \Illuminate\Support\Str::startsWith($ref['label'], ['CVE-', 'GHSA-']); @endphp
                                    <a href="{{ $ref['url'] }}" target="_blank" rel="noopener noreferrer"
                                       class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset
                                              {{ $isCve
                                                 ? 'bg-indigo-50 text-indigo-700 ring-indigo-600/20'
                                                 : 'bg-slate-50 text-slate-600 ring-slate-500/20 hover:bg-slate-100' }}">
                                        @if ($isCve)<span class="font-semibold">⚑</span>@endif
                                        {{ $ref['label'] }}
                                        <span class="text-slate-400">↗</span>
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="rounded-xl border border-dashed border-slate-300 bg-white p-10 text-center">
                <p class="text-sm font-medium text-slate-700">No findings for {{ $scan->store?->name ?? 'this store' }}</p>
                <p class="mt-1 text-sm text-slate-500">
                    {{ $severity ? 'No findings at this severity. Clear the filter to see all.' : 'This scan reported a clean result.' }}
                </p>
            </div>
        @endforelse
    </div>
@endsection
