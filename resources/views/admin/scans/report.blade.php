@extends('admin.layout')
@section('title', 'Report · '.$scan->public_id)
@section('heading', 'Scan report')
@section('content')
    @php
        $sevColors = [
            'critical' => '#ef4444', 'high' => '#f97316', 'medium' => '#f59e0b',
            'low' => '#0ea5e9', 'info' => '#a1a1aa', 'error' => '#71717a',
        ];
        $sevLabels = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'info' => 'Info', 'error' => 'Error'];
        $gradeHex = fn ($g) => match ($g) {
            'A' => '#10b981', 'B' => '#84cc16', 'C' => '#f59e0b', 'D' => '#f97316', 'F' => '#ef4444', default => '#52525b',
        };
        $card = 'rounded-xl border border-red-900/30 bg-zinc-900 shadow-sm shadow-black/40';
        $C = 339.292; // 2πr for r=54
        $findingCap = 15;
        // First scanned section is the default active tab; else the first section.
        $activeKey = collect($sections)->firstWhere('scanned', true)['key'] ?? ($sections[0]['key'] ?? null);
    @endphp

    <div data-report class="mx-auto max-w-5xl space-y-6">

        {{-- Cover / header --}}
        <div class="{{ $card }} overflow-hidden">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-zinc-800 bg-gradient-to-r from-red-950/40 to-transparent px-6 py-5">
                <div>
                    <div class="font-display text-xs font-semibold uppercase tracking-[0.2em] text-red-400/80">Site Health &amp; Security Report</div>
                    <h1 class="font-display mt-1 text-2xl font-semibold text-zinc-100">{{ $scan->site?->name ?? 'Unknown site' }}</h1>
                    <a href="{{ $scan->site?->primary_url }}" target="_blank" rel="noopener noreferrer" class="text-sm text-zinc-500 hover:text-zinc-300">{{ $scan->site?->primary_url }}</a>
                </div>
                <div class="flex items-center gap-2 print-hide">
                    <button type="button" data-print class="rounded-lg border border-zinc-700 px-3 py-1.5 text-sm font-medium text-zinc-300 hover:bg-zinc-800 hover:text-white">Print / PDF</button>
                    <a href="{{ route('admin.scans.show', $scan) }}" class="rounded-lg border border-zinc-700 px-3 py-1.5 text-sm font-medium text-zinc-300 hover:bg-zinc-800 hover:text-white">All findings</a>
                    <a href="{{ route('admin.scans.index') }}" class="text-sm font-medium text-zinc-500 hover:text-zinc-300">← Scans</a>
                </div>
            </div>
            <div class="grid grid-cols-2 gap-px bg-zinc-800 text-sm sm:grid-cols-4">
                @php
                    $meta = [
                        ['Scan', $scan->public_id],
                        ['Date', $scan->started_at?->toDayDateTimeString() ?? '—'],
                        ['Trigger', ucfirst(str_replace('_', ' ', (string) $scan->trigger))],
                        ['Status', ucfirst(str_replace('_', ' ', (string) $scan->status))],
                    ];
                @endphp
                @foreach ($meta as [$k, $v])
                    <div class="bg-zinc-900 px-6 py-3">
                        <div class="text-xs uppercase tracking-wide text-zinc-500">{{ $k }}</div>
                        <div class="mt-0.5 font-medium text-zinc-200">{{ $v }}</div>
                    </div>
                @endforeach
            </div>
        </div>

        @foreach ($notes ?? [] as $note)
            <div class="rounded-xl border border-amber-700/40 bg-amber-950/20 px-5 py-3 text-sm text-amber-200">
                <span class="font-semibold">{{ $note }}.</span>
                <a href="{{ route('admin.sites.edit', $scan->site) }}" class="text-amber-300 underline hover:text-amber-100">Add a source repository</a> or choose a scan template without code checks.
            </div>
        @endforeach

        {{-- Overall scorecard --}}
        <div class="grid gap-6 lg:grid-cols-3">
            <div class="{{ $card }} flex flex-col items-center justify-center p-6">
                <div class="relative h-44 w-44">
                    @php $s = $overall_score ?? 0; $len = $C * $s / 100; $gh = $gradeHex($overall_grade); @endphp
                    <svg viewBox="0 0 120 120" class="h-44 w-44 -rotate-90">
                        <circle cx="60" cy="60" r="54" fill="none" stroke="#27272a" stroke-width="12"/>
                        @if ($overall_score !== null)
                            <circle cx="60" cy="60" r="54" fill="none" stroke="{{ $gh }}" stroke-width="12"
                                    stroke-dasharray="{{ $len }} {{ $C - $len }}" stroke-linecap="round"/>
                        @endif
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <span class="font-display text-4xl font-bold text-zinc-100">{{ $overall_score ?? '—' }}</span>
                        @if ($overall_grade)
                            <span class="mt-0.5 text-sm font-semibold" style="color: {{ $gh }}">Grade {{ $overall_grade }}</span>
                        @endif
                    </div>
                </div>
                <div class="mt-3 text-center">
                    <div class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-200">Overall score</div>
                    <div class="mt-0.5 text-xs text-zinc-500">{{ $total_issues }} {{ \Illuminate\Support\Str::plural('issue', $total_issues) }} across scanned areas</div>
                </div>
            </div>

            <div class="lg:col-span-2 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-3 content-start">
                @foreach ($sections as $sec)
                    <button type="button" data-tab-link="{{ $sec['key'] }}"
                            class="{{ $card }} p-4 text-left transition hover:ring-1 hover:ring-red-800/60"
                            style="border-left: 3px solid {{ $sec['accent'] }}">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-semibold uppercase tracking-wide text-zinc-300">{{ $sec['label'] }}</span>
                            @if ($sec['scanned'])
                                <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-bold text-white" style="background: {{ $gradeHex($sec['grade']) }}">{{ $sec['grade'] }}</span>
                            @endif
                        </div>
                        @if ($sec['scanned'])
                            <div class="mt-2 font-display text-2xl font-bold text-zinc-100">{{ $sec['score'] }}<span class="text-sm font-normal text-zinc-600">/100</span></div>
                            <div class="mt-0.5 text-xs text-zinc-500">{{ $sec['issues'] }} {{ \Illuminate\Support\Str::plural('issue', $sec['issues']) }} · {{ $sec['checks_run'] }} {{ \Illuminate\Support\Str::plural('check', $sec['checks_run']) }}</div>
                        @else
                            <div class="mt-2 text-sm text-zinc-600">Not scanned</div>
                        @endif
                    </button>
                @endforeach
            </div>
        </div>

        {{-- Tab bar --}}
        <div data-report-tabs class="sticky top-0 z-10 -mx-1 flex gap-1 overflow-x-auto border-b border-zinc-800 bg-zinc-950/90 px-1 py-1 backdrop-blur print-hide">
            @foreach ($sections as $sec)
                <button type="button" data-tab="{{ $sec['key'] }}"
                        class="report-tab flex shrink-0 items-center gap-2 rounded-t-lg px-3.5 py-2 text-sm font-medium text-zinc-400 hover:text-zinc-100 {{ $sec['key'] === $activeKey ? 'tab-active' : '' }}">
                    <span class="h-2 w-2 rounded-full" style="background: {{ $sec['accent'] }}"></span>
                    {{ $sec['label'] }}
                    @if ($sec['scanned'])
                        <span class="rounded px-1.5 py-0.5 text-[10px] font-bold text-white" style="background: {{ $gradeHex($sec['grade']) }}">{{ $sec['grade'] }}</span>
                    @else
                        <span class="rounded bg-zinc-800 px-1.5 py-0.5 text-[10px] font-medium text-zinc-500">—</span>
                    @endif
                </button>
            @endforeach
        </div>

        {{-- Sections (one visible at a time; print reveals all) --}}
        @foreach ($sections as $sec)
            <section data-section="{{ $sec['key'] }}" id="section-{{ $sec['key'] }}"
                     class="{{ $card }} report-section overflow-hidden {{ $sec['key'] === $activeKey ? '' : 'hidden' }}">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-800 px-6 py-4" style="background: linear-gradient(90deg, {{ $sec['accent'] }}14, transparent)">
                    <div class="flex items-center gap-3">
                        <span class="h-3 w-3 rounded-full" style="background: {{ $sec['accent'] }}"></span>
                        <div>
                            <h2 class="font-display text-base font-semibold uppercase tracking-wide text-zinc-100">{{ $sec['label'] }}</h2>
                            <p class="text-xs text-zinc-500">{{ $sec['blurb'] }}</p>
                        </div>
                    </div>
                    @if ($sec['scanned'])
                        <div class="flex items-center gap-3">
                            <div class="font-display text-xl font-bold text-zinc-100">{{ $sec['score'] }}<span class="text-xs font-normal text-zinc-600">/100</span></div>
                            <span class="flex h-9 w-9 items-center justify-center rounded-full text-sm font-bold text-white" style="background: {{ $gradeHex($sec['grade']) }}">{{ $sec['grade'] }}</span>
                        </div>
                    @endif
                </div>

                <div class="p-6">
                    @if (! $sec['scanned'])
                        <div class="rounded-lg border border-dashed border-zinc-700 px-5 py-8 text-center">
                            <p class="text-sm font-medium text-zinc-300">Not scanned</p>
                            <p class="mt-1 text-sm text-zinc-500">No {{ strtolower($sec['label']) }} checks ran in this scan.
                                <a href="{{ route('admin.sites.edit', $scan->site) }}" class="text-red-400 hover:text-red-300">Enable them in the scan profile →</a>
                            </p>
                        </div>
                    @elseif ($sec['issues'] === 0)
                        <div class="rounded-lg border border-emerald-800/40 bg-emerald-950/20 px-5 py-6 text-center">
                            <p class="text-sm font-semibold text-emerald-300">All clear</p>
                            <p class="mt-1 text-sm text-zinc-500">{{ $sec['checks_run'] }} {{ \Illuminate\Support\Str::plural('check', $sec['checks_run']) }} passed with no issues.</p>
                        </div>
                    @else
                        {{-- Severity breakdown bar --}}
                        <div class="mb-5">
                            <div class="flex h-2.5 w-full overflow-hidden rounded-full bg-zinc-800">
                                @foreach ($sec['breakdown'] as $sev => $n)
                                    <div style="width: {{ $sec['issues'] > 0 ? round($n / $sec['issues'] * 100, 2) : 0 }}%; background: {{ $sevColors[$sev] ?? '#71717a' }}"
                                         title="{{ $sevLabels[$sev] ?? $sev }}: {{ $n }}"></div>
                                @endforeach
                            </div>
                            <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                                @foreach ($sec['breakdown'] as $sev => $n)
                                    <span class="inline-flex items-center gap-1.5 text-zinc-400">
                                        <span class="h-2 w-2 rounded-full" style="background: {{ $sevColors[$sev] ?? '#71717a' }}"></span>
                                        {{ $sevLabels[$sev] ?? $sev }} <span class="font-semibold text-zinc-200">{{ $n }}</span>
                                    </span>
                                @endforeach
                            </div>
                        </div>

                        @php $head = $sec['findings']->take($findingCap); $rest = $sec['findings']->slice($findingCap); @endphp
                        <div class="space-y-3">
                            @foreach ($head as $finding)
                                @include('admin.scans._finding', ['finding' => $finding])
                            @endforeach
                        </div>

                        @if ($rest->isNotEmpty())
                            <div data-more id="more-{{ $sec['key'] }}" class="mt-3 hidden space-y-3">
                                @foreach ($rest as $finding)
                                    @include('admin.scans._finding', ['finding' => $finding])
                                @endforeach
                            </div>
                            <button type="button" data-show-all="more-{{ $sec['key'] }}"
                                    class="mt-4 w-full rounded-lg border border-zinc-700 px-4 py-2 text-sm font-medium text-zinc-300 hover:bg-zinc-800 hover:text-white print-hide">
                                Show all {{ $sec['findings']->count() }} {{ $sec['label'] }} findings
                            </button>
                        @endif
                    @endif
                </div>
            </section>
        @endforeach

        <p class="pt-2 text-center text-xs text-zinc-600">Generated by Rx Scanner · {{ now()->toDayDateTimeString() }}</p>
    </div>
@endsection
