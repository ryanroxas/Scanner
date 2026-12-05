@extends('admin.layout')
@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@section('content')
    @php
        $sevColors = [
            'critical' => '#ef4444', 'high' => '#f97316', 'medium' => '#f59e0b',
            'low' => '#0ea5e9', 'info' => '#a1a1aa',
        ];
        // Dark-red ramp for the bar charts (trend + categories), brightest first.
        $redRamp = ['#dc2626', '#b91c1c', '#991b1b', '#7f1d1d', '#5b1414'];
        $sevLabel = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'info' => 'Info'];
        $openTotal = array_sum($severity);

        $tiles = [
            ['label' => 'Sites monitored', 'value' => $stats['sites'], 'tone' => 'text-zinc-100', 'sub' => 'under continuous scan'],
            ['label' => 'Open findings', 'value' => $stats['open_findings'], 'tone' => 'text-zinc-100', 'sub' => 'latest scan per site'],
            ['label' => 'Critical', 'value' => $stats['critical'], 'tone' => 'text-red-400', 'sub' => 'needs immediate action'],
            ['label' => 'High', 'value' => $stats['high'], 'tone' => 'text-orange-400', 'sub' => 'prioritise this week'],
            ['label' => 'Advisory bulletins', 'value' => $stats['advisories'], 'tone' => 'text-zinc-100',
                'sub' => $stats['advisory_synced_at'] ? 'synced '.$stats['advisory_synced_at']->diffForHumans() : 'not synced yet',
                'fresh' => $stats['advisories'] ? $stats['advisory_fresh'] : null],
        ];
        $card = 'rounded-xl border border-red-900/30 bg-zinc-900 p-5 shadow-sm shadow-black/40';
    @endphp

    {{-- Stat tiles --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-5">
        @foreach ($tiles as $t)
            <div class="{{ $card }}">
                <div class="flex items-center justify-between">
                    <div class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ $t['label'] }}</div>
                    @if (array_key_exists('fresh', $t) && $t['fresh'] !== null)
                        @if ($t['fresh'])
                            <span class="rounded-full bg-emerald-500/15 px-2 py-0.5 text-[10px] font-semibold uppercase text-emerald-300 ring-1 ring-inset ring-emerald-500/30">fresh</span>
                        @else
                            <span class="rounded-full bg-amber-500/15 px-2 py-0.5 text-[10px] font-semibold uppercase text-amber-300 ring-1 ring-inset ring-amber-500/30">stale</span>
                        @endif
                    @endif
                </div>
                <div class="mt-2 text-3xl font-semibold {{ $t['tone'] }}">{{ $t['value'] }}</div>
                <div class="mt-1 text-xs text-zinc-600">{{ $t['sub'] }}</div>
            </div>
        @endforeach
    </div>

    {{-- Posture donut + trend --}}
    <div class="mt-5 grid grid-cols-1 gap-5 lg:grid-cols-3">
        {{-- Severity distribution --}}
        <div class="{{ $card }}">
            <h2 class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">Security posture</h2>
            <p class="text-xs text-zinc-500">Open findings by severity</p>
            <div class="mt-4 flex items-center gap-5">
                <div class="relative h-40 w-40 shrink-0">
                    @php $C = 339.292; $offset = 0; @endphp
                    <svg viewBox="0 0 120 120" class="h-40 w-40 -rotate-90">
                        <circle cx="60" cy="60" r="54" fill="none" stroke="#27272a" stroke-width="12"/>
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
                        <span class="text-2xl font-semibold text-zinc-100">{{ $openTotal }}</span>
                        <span class="text-[11px] text-zinc-500">open</span>
                    </div>
                </div>
                <div class="flex-1 space-y-1.5">
                    @foreach ($severity as $sev => $n)
                        <div class="flex items-center justify-between text-sm">
                            <span class="flex items-center gap-2 text-zinc-400">
                                <span class="h-2.5 w-2.5 rounded-full" style="background: {{ $sevColors[$sev] }}"></span>
                                {{ $sevLabel[$sev] }}
                            </span>
                            <span class="font-semibold text-zinc-100">{{ $n }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Findings trend --}}
        <div class="{{ $card }} lg:col-span-2">
            <h2 class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">Findings trend</h2>
            <p class="text-xs text-zinc-500">Total findings per recent scan</p>
            @php $tmax = max(1, ...array_map(fn ($t) => $t['total'], $trend ?: [['total' => 0]])); @endphp
            @if (empty($trend))
                <div class="mt-10 text-center text-sm text-zinc-600">No scans yet.</div>
            @else
                <div class="mt-6 flex h-40 items-end gap-2">
                    @foreach ($trend as $pt)
                        <div class="group flex flex-1 flex-col items-center justify-end">
                            <span class="mb-1 text-[11px] font-medium text-zinc-400">{{ $pt['total'] }}</span>
                            <div class="w-full rounded-t shadow-[0_0_6px_rgba(127,29,29,0.35)] transition hover:brightness-125"
                                 style="height: {{ max(3, (int) round($pt['total'] / $tmax * 130)) }}px; background: {{ $redRamp[$loop->index % count($redRamp)] }}"
                                 title="Scan {{ $pt['label'] }}: {{ $pt['total'] }} findings"></div>
                            <span class="mt-1 truncate text-[10px] text-zinc-600">{{ $pt['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    {{-- Top categories --}}
    <div class="mt-5 {{ $card }}">
        <h2 class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">Top finding categories</h2>
        <p class="text-xs text-zinc-500">Where the open issues concentrate</p>
        @php $cmax = max(1, ...array_map(fn ($c) => $c['count'], $categories ?: [['count' => 0]])); @endphp
        @if (empty($categories))
            <div class="mt-6 text-sm text-zinc-600">No open findings.</div>
        @else
            <div class="mt-4 space-y-3">
                @foreach ($categories as $c)
                    <div>
                        <div class="mb-1 flex items-center justify-between text-xs">
                            <span class="font-mono text-zinc-400">{{ $c['key'] }}</span>
                            <span class="font-semibold text-zinc-100">{{ $c['count'] }}</span>
                        </div>
                        <div class="h-2 w-full overflow-hidden rounded-full bg-zinc-800">
                            <div class="h-full rounded-full shadow-[0_0_5px_rgba(127,29,29,0.35)]" style="width: {{ max(4, (int) round($c['count'] / $cmax * 100)) }}%; background: {{ $redRamp[$loop->index % count($redRamp)] }}"></div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Bulletins + recent scans --}}
    <div class="mt-5 grid grid-cols-1 gap-5 lg:grid-cols-2">
        {{-- Security bulletins feed --}}
        <div class="overflow-hidden rounded-xl border border-red-900/30 bg-zinc-900 shadow-sm shadow-black/40">
            <div class="flex items-center justify-between border-b border-zinc-800 px-5 py-3">
                <div>
                    <h2 class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">Security bulletins</h2>
                    <p class="text-xs text-zinc-500">Latest synced CVE / GHSA advisories</p>
                </div>
                <span class="h-2 w-2 rounded-full {{ $stats['advisory_fresh'] ? 'bg-emerald-500' : 'bg-zinc-600' }}" title="advisory feed"></span>
            </div>
            @if ($advisories->isEmpty())
                <div class="px-5 py-10 text-center text-sm text-zinc-500">
                    No advisories synced yet.<br>
                    <span class="text-xs text-zinc-600">Run <code class="rounded bg-zinc-800 px-1 text-zinc-300">php artisan scanner:advisory-sync</code> to populate the feed.</span>
                </div>
            @else
                <ul class="divide-y divide-zinc-800">
                    @foreach ($advisories as $a)
                        @php $url = \App\Scanner\Reporting\References::advisoryUrl((string) $a->external_id)
                            ?? (is_array($a->references) && ! empty($a->references) ? $a->references[0] : null)
                            ?? 'https://osv.dev/vulnerability/'.$a->external_id; @endphp
                        <li class="px-5 py-3">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($url)
                                        <a href="{{ $url }}" target="_blank" rel="noopener noreferrer"
                                           class="font-mono text-sm font-semibold text-red-400 hover:text-red-300">{{ $a->external_id }} ↗</a>
                                    @else
                                        <span class="font-mono text-sm font-semibold text-zinc-200">{{ $a->external_id }}</span>
                                    @endif
                                    @if ($a->severity)
                                        <x-severity-badge :severity="strtolower($a->severity)" />
                                    @endif
                                    @if ($a->cvss)
                                        <span class="rounded bg-zinc-800 px-1.5 py-0.5 text-[11px] font-medium text-zinc-300">CVSS {{ $a->cvss }}</span>
                                    @endif
                                </div>
                                <p class="mt-1 truncate text-sm text-zinc-400">{{ $a->summary ?: $a->package }}</p>
                                <p class="mt-0.5 text-xs text-zinc-600">
                                    {{ $a->ecosystem }} · {{ $a->package }}
                                    @if ($a->synced_at) · {{ \Illuminate\Support\Carbon::parse($a->synced_at)->diffForHumans() }} @endif
                                </p>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        {{-- Recent scans --}}
        <div class="overflow-hidden rounded-xl border border-red-900/30 bg-zinc-900 shadow-sm shadow-black/40">
            <div class="flex items-center justify-between border-b border-zinc-800 px-5 py-3">
                <h2 class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">Recent scans</h2>
                <a href="{{ route('admin.scans.index') }}" class="text-sm font-medium text-red-400 hover:text-red-300">View all →</a>
            </div>
            @if ($recent_scans->isEmpty())
                <div class="px-5 py-10 text-center text-sm text-zinc-500">No scans yet. Add a site to get started.</div>
            @else
                <ul class="divide-y divide-zinc-800">
                    @foreach ($recent_scans as $scan)
                        @php $counts = $scan->summary_counts ?? []; @endphp
                        <li>
                            <a href="{{ route('admin.scans.show', $scan) }}"
                               class="flex items-center justify-between gap-3 px-5 py-3 transition hover:bg-zinc-800/50">
                                <div class="min-w-0">
                                    <span class="font-mono text-sm font-medium text-red-400">{{ $scan->public_id }}</span>
                                    <span class="ml-2 text-sm text-zinc-300">{{ $scan->site?->name ?? '—' }}</span>
                                    <div class="text-xs text-zinc-600">{{ $scan->status }} · {{ $scan->started_at?->diffForHumans() ?? '—' }}</div>
                                </div>
                                <div class="flex shrink-0 flex-wrap items-center justify-end gap-1.5">
                                    @foreach (['critical', 'high', 'medium', 'low', 'info'] as $sev)
                                        @if (!empty($counts[$sev]))
                                            <span class="inline-flex items-center gap-1">
                                                <x-severity-badge :severity="$sev" />
                                                <span class="text-xs font-semibold text-zinc-300">{{ $counts[$sev] }}</span>
                                            </span>
                                        @endif
                                    @endforeach
                                </div>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
@endsection
