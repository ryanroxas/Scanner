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
            @php $refs = \App\Scanner\Reporting\References::forFinding($finding); @endphp
            <div class="rounded-xl border border-red-900/30 bg-zinc-900 p-4 shadow-sm shadow-black/40">
                <div class="flex items-start gap-3">
                    <x-severity-badge :severity="$finding->severity" class="mt-0.5 shrink-0" />
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium text-zinc-100">{{ $finding->title }}</span>
                            <span class="rounded bg-zinc-800 px-1.5 py-0.5 font-mono text-[11px] text-zinc-400">{{ $finding->check_key }}</span>
                        </div>
                        <p class="mt-1.5 text-sm text-zinc-400">{{ \App\Scanner\Reporting\Remediation::forFinding($finding) }}</p>

                        @if (!empty($refs))
                            <div class="mt-2.5 flex flex-wrap gap-2">
                                @foreach ($refs as $ref)
                                    @php $isCve = \Illuminate\Support\Str::startsWith($ref['label'], ['CVE-', 'GHSA-']); @endphp
                                    <a href="{{ $ref['url'] }}" target="_blank" rel="noopener noreferrer"
                                       class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset
                                              {{ $isCve
                                                 ? 'bg-red-500/15 text-red-300 ring-red-500/30'
                                                 : 'bg-zinc-800 text-zinc-300 ring-zinc-700 hover:bg-zinc-700' }}">
                                        @if ($isCve)<span class="font-semibold">⚑</span>@endif
                                        {{ $ref['label'] }}
                                        <span class="text-zinc-500">↗</span>
                                    </a>
                                @endforeach
                            </div>
                        @endif

                        @if ($adv = $finding->advisory)
                            <details class="mt-3 rounded-lg border border-zinc-800 bg-zinc-950/50 px-3 py-2">
                                <summary class="flex cursor-pointer select-none items-center gap-2 text-sm font-medium text-zinc-300 hover:text-zinc-100">
                                    Advisory bulletin
                                    <span class="font-mono text-xs text-zinc-500">{{ $adv->external_id }}</span>
                                </summary>
                                <div class="mt-3 space-y-3">
                                    <div class="flex flex-wrap gap-2 text-xs">
                                        @if ($adv->severity)
                                            <span class="rounded bg-zinc-800 px-2 py-0.5 text-zinc-300">Severity: <span class="font-medium capitalize">{{ $adv->severity }}</span></span>
                                        @endif
                                        @if ($adv->cvss)
                                            <span class="rounded bg-zinc-800 px-2 py-0.5 font-mono text-zinc-300">CVSS {{ $adv->cvss }}</span>
                                        @endif
                                        @if (!empty($adv->fixed_versions))
                                            <span class="rounded bg-emerald-500/15 px-2 py-0.5 font-medium text-emerald-300 ring-1 ring-inset ring-emerald-500/30">Fixed in {{ implode(', ', $adv->fixed_versions) }}</span>
                                        @endif
                                        @if ($adv->synced_at)
                                            <span class="rounded bg-zinc-800 px-2 py-0.5 text-zinc-500">Synced {{ $adv->synced_at->diffForHumans() }}</span>
                                        @endif
                                    </div>

                                    @if ($adv->summary)
                                        <p class="text-sm font-medium text-zinc-200">{{ $adv->summary }}</p>
                                    @endif

                                    @if ($adv->details)
                                        {{-- OSV `details` is untrusted external Markdown: strip raw HTML and unsafe links. --}}
                                        <div class="rx-md text-sm text-zinc-400">
                                            {!! \Illuminate\Support\Str::markdown($adv->details, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
                                        </div>
                                    @elseif (! $adv->summary)
                                        <p class="text-sm text-zinc-500">No bulletin text was published for this advisory. Follow the reference links above for details.</p>
                                    @endif
                                </div>
                            </details>
                        @endif
                    </div>
                </div>
            </div>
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
