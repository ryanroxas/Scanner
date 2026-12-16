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

            @php
                // Only fields the check already stored in detail; Blade escapes each one.
                $d = is_array($finding->detail) ? $finding->detail : [];
                $str = fn (string $k): ?string => isset($d[$k]) && is_scalar($d[$k]) && (string) $d[$k] !== '' ? (string) $d[$k] : null;
                $isError = $finding->severity === \App\Scanner\Severity::Error;
                $isCode = \App\Scanner\Checks\CheckCatalog::category((string) $finding->check_key) === \App\Scanner\Checks\CheckCategory::CODE;
                $errorText = $isError ? $str('error') : null;
                $fixed = $isCode ? $str('fixed_version') : null;
                $location = $isCode && $str('file') !== null ? $str('file').($str('line') !== null ? ':'.$str('line') : '') : null;
                $resolution = $isCode ? $str('resolution') : null;
                $primaryUrl = $isCode ? $str('primary_url') : null;
            @endphp
            @if ($errorText !== null)
                <p class="mt-2 break-words rounded bg-zinc-950/60 px-2 py-1 font-mono text-xs text-zinc-400">{{ $errorText }}</p>
            @endif
            @if ($fixed !== null || $location !== null || $resolution !== null || $primaryUrl !== null)
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                    @if ($location !== null)
                        <span class="rounded bg-zinc-800 px-2 py-0.5 font-mono text-zinc-300">{{ $location }}</span>
                    @endif
                    @if ($fixed !== null)
                        <span class="rounded bg-emerald-500/15 px-2 py-0.5 font-medium text-emerald-300 ring-1 ring-inset ring-emerald-500/30">Fixed in {{ $fixed }}</span>
                    @endif
                    @if ($primaryUrl !== null)
                        @if (str_starts_with($primaryUrl, 'https://'))
                            <a href="{{ $primaryUrl }}" target="_blank" rel="noopener noreferrer" class="text-zinc-400 underline hover:text-zinc-200">{{ $primaryUrl }}</a>
                        @else
                            <span class="text-zinc-500">{{ $primaryUrl }}</span>
                        @endif
                    @endif
                </div>
                @if ($resolution !== null)
                    <p class="mt-1.5 text-sm text-zinc-300">Resolution: {{ $resolution }}</p>
                @endif
            @endif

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
