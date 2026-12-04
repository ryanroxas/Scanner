@extends('admin.layout')
@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@section('content')
    @php
        $sevColors = [
            'critical' => '#e11d48', 'high' => '#ea580c', 'medium' => '#d97706',
            'low' => '#0284c7', 'info' => '#64748b',
        ];
        $sevLabel = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'info' => 'Info'];
        $openTotal = array_sum($severity);

        $tiles = [
            ['label' => 'Stores monitored', 'value' => $stats['stores'], 'tone' => 'text-slate-900', 'sub' => 'under continuous scan'],
            ['label' => 'Open findings', 'value' => $stats['open_findings'], 'tone' => 'text-slate-900', 'sub' => 'latest scan per store'],
            ['label' => 'Critical', 'value' => $stats['critical'], 'tone' => 'text-rose-600', 'sub' => 'needs immediate action'],
            ['label' => 'High', 'value' => $stats['high'], 'tone' => 'text-orange-600', 'sub' => 'prioritise this week'],
            ['label' => 'Advisory bulletins', 'value' => $stats['advisories'], 'tone' => 'text-slate-900',
                'sub' => $stats['advisory_synced_at'] ? 'synced '.$stats['advisory_synced_at']->diffForHumans() : 'not synced yet',
                'fresh' => $stats['advisories'] ? $stats['advisory_fresh'] : null],
        ];
    @endphp

    {{-- Stat tiles --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-5">
        @foreach ($tiles as $t)
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <div class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ $t['label'] }}</div>
                    @if (array_key_exists('fresh', $t) && $t['fresh'] !== null)
                        @if ($t['fresh'])
                            <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold uppercase text-emerald-700 ring-1 ring-inset ring-emerald-600/20">fresh</span>
                        @else
                            <span class="rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold uppercase text-amber-700 ring-1 ring-inset ring-amber-600/20">stale</span>
                        @endif
                    @endif
                </div>
                <div class="mt-2 text-3xl font-semibold {{ $t['tone'] }}">{{ $t['value'] }}</div>
                <div class="mt-1 text-xs text-slate-400">{{ $t['sub'] }}</div>
            </div>
        @endforeach
    </div>

    {{-- Posture donut + trend --}}
    <div class="mt-5 grid grid-cols-1 gap-5 lg:grid-cols-3">
        {{-- Severity distribution --}}
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-sm font-semibold text-slate-900">Security posture</h2>
            <p class="text-xs text-slate-400">Open findings by severity</p>
            <div class="mt-4 flex items-center gap-5">
                <div class="relative h-40 w-40 shrink-0">
                    @php $C = 339.292; $offset = 0; @endphp
                    <svg viewBox="0 0 120 120" class="h-40 w-40 -rotate-90">
                        <circle cx="60" cy="60" r="54" fill="none" stroke="#e2e8f0" stroke-width="12"/>
                        @foreach ($severity as $sev => $n)
                            @if ($n > 0 && $openTotal > 0)
                                @php $len = ($n / $openTotal) * $C; @endphp
                                <circle cx="60" cy="60" r="54" fill="none" stroke="{{ $sevColors[$sev] }}" stroke-width="12"
                                        stroke-dasharray="{{ $len }} {{ $C - $len }}" stroke-dashoffset="{{ -$offset }}"
                                        stroke-linecap="butt"/>
                                @php $offset += $len; @endphp
                            @endif
                        @endforeach
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-2xl font-semibold text-slate-900">{{ $openTotal }}</span>
                        <span class="text-[11px] text-slate-400">open</span>
                    </div>
                </div>
                <div class="flex-1 space-y-1.5">
                    @foreach ($severity as $sev => $n)
                        <div class="flex items-center justify-between text-sm">
                            <span class="flex items-center gap-2 text-slate-600">
                                <span class="h-2.5 w-2.5 rounded-full" style="background: {{ $sevColors[$sev] }}"></span>
                                {{ $sevLabel[$sev] }}
                            </span>
                            <span class="font-semibold text-slate-900">{{ $n }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Findings trend --}}
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
            <h2 class="text-sm font-semibold text-slate-900">Findings trend</h2>
            <p class="text-xs text-slate-400">Total findings per recent scan</p>
            @php $tmax = max(1, ...array_map(fn ($t) => $t['total'], $trend ?: [['total' => 0]])); @endphp
            @if (empty($trend))
                <div class="mt-10 text-center text-sm text-slate-400">No scans yet.</div>
            @else
                <div class="mt-6 flex h-40 items-end gap-2">
                    @foreach ($trend as $pt)
                        <div class="group flex flex-1 flex-col items-center justify-end">
                            <span class="mb-1 text-[11px] font-medium text-slate-500">{{ $pt['total'] }}</span>
                            <div class="w-full rounded-t bg-indigo-500/80 transition group-hover:bg-indigo-600"
                                 style="height: {{ max(3, (int) round($pt['total'] / $tmax * 130)) }}px"
                                 title="Scan {{ $pt['label'] }}: {{ $pt['total'] }} findings"></div>
                            <span class="mt-1 truncate text-[10px] text-slate-400">{{ $pt['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    {{-- Top categories --}}
    <div class="mt-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-sm font-semibold text-slate-900">Top finding categories</h2>
        <p class="text-xs text-slate-400">Where the open issues concentrate</p>
        @php $cmax = max(1, ...array_map(fn ($c) => $c['count'], $categories ?: [['count' => 0]])); @endphp
        @if (empty($categories))
            <div class="mt-6 text-sm text-slate-400">No open findings.</div>
        @else
            <div class="mt-4 space-y-3">
                @foreach ($categories as $c)
                    <div>
                        <div class="mb-1 flex items-center justify-between text-xs">
                            <span class="font-mono text-slate-600">{{ $c['key'] }}</span>
                            <span class="font-semibold text-slate-900">{{ $c['count'] }}</span>
                        </div>
                        <div class="h-2 w-full overflow-hidden rounded-full bg-slate-100">
                            <div class="h-full rounded-full bg-indigo-500" style="width: {{ max(4, (int) round($c['count'] / $cmax * 100)) }}%"></div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Bulletins + recent scans --}}
    <div class="mt-5 grid grid-cols-1 gap-5 lg:grid-cols-2">
        {{-- Security bulletins feed --}}
        <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Security bulletins</h2>
                    <p class="text-xs text-slate-400">Latest synced CVE / GHSA advisories</p>
                </div>
                <span class="h-2 w-2 rounded-full {{ $stats['advisory_fresh'] ? 'bg-emerald-500' : 'bg-slate-300' }}" title="advisory feed"></span>
            </div>
            @if ($advisories->isEmpty())
                <div class="px-5 py-10 text-center text-sm text-slate-400">
                    No advisories synced yet.<br>
                    <span class="text-xs">Run <code class="rounded bg-slate-100 px-1">php artisan scanner:advisories:sync</code> to populate the feed.</span>
                </div>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($advisories as $a)
                        @php $url = \App\Scanner\Reporting\References::advisoryUrl((string) $a->external_id)
                            ?? (is_array($a->references) ? ($a->references[0] ?? null) : null); @endphp
                        <li class="px-5 py-3">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($url)
                                            <a href="{{ $url }}" target="_blank" rel="noopener noreferrer"
                                               class="font-mono text-sm font-semibold text-indigo-600 hover:text-indigo-500">{{ $a->external_id }} ↗</a>
                                        @else
                                            <span class="font-mono text-sm font-semibold text-slate-800">{{ $a->external_id }}</span>
                                        @endif
                                        @if ($a->severity)
                                            <x-severity-badge :severity="strtolower($a->severity)" />
                                        @endif
                                        @if ($a->cvss)
                                            <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-medium text-slate-600">CVSS {{ $a->cvss }}</span>
                                        @endif
                                    </div>
                                    <p class="mt-1 truncate text-sm text-slate-600">{{ $a->summary ?: $a->package }}</p>
                                    <p class="mt-0.5 text-xs text-slate-400">
                                        {{ $a->ecosystem }} · {{ $a->package }}
                                        @if ($a->synced_at) · {{ \Illuminate\Support\Carbon::parse($a->synced_at)->diffForHumans() }} @endif
                                    </p>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        {{-- Recent scans --}}
        <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                <h2 class="text-sm font-semibold text-slate-900">Recent scans</h2>
                <a href="{{ route('admin.scans.index') }}" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">View all →</a>
            </div>
            @if ($recent_scans->isEmpty())
                <div class="px-5 py-10 text-center text-sm text-slate-400">No scans yet. Add a store to get started.</div>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($recent_scans as $scan)
                        @php $counts = $scan->summary_counts ?? []; @endphp
                        <li class="flex items-center justify-between px-5 py-3">
                            <div class="min-w-0">
                                <a href="{{ route('admin.scans.show', $scan) }}" class="font-medium text-indigo-600 hover:text-indigo-500">#{{ $scan->id }}</a>
                                <span class="ml-2 text-sm text-slate-700">{{ $scan->store?->name ?? '—' }}</span>
                                <div class="text-xs text-slate-400">{{ $scan->status }} · {{ $scan->started_at?->diffForHumans() ?? '—' }}</div>
                            </div>
                            <div class="flex shrink-0 flex-wrap items-center justify-end gap-1.5">
                                @foreach (['critical', 'high', 'medium', 'low', 'info'] as $sev)
                                    @if (!empty($counts[$sev]))
                                        <span class="inline-flex items-center gap-1">
                                            <x-severity-badge :severity="$sev" />
                                            <span class="text-xs font-semibold text-slate-700">{{ $counts[$sev] }}</span>
                                        </span>
                                    @endif
                                @endforeach
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
@endsection
