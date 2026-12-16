@extends('admin.layout')
@section('title', 'Edit '.$site->name)
@section('heading', 'Edit site')
@section('content')
    @php
        $enabledSet = $enabled === null ? null : array_flip($enabled);
        // Data for the live "will scan" preview.
        $tplChecks = [];
        foreach ($templates as $tk => $tm) {
            $tplChecks[$tk] = $tk === \App\Scanner\Checks\ScanTemplate::CUSTOM
                ? null // custom: resolved client-side from the ticked boxes
                : \App\Scanner\Checks\ScanTemplate::checksFor($tk);
        }
        $checkMeta = [];
        foreach ($groups as $gName => $gChecks) {
            foreach ($gChecks as $cKey => $cMeta) {
                $checkMeta[$cKey] = [
                    'label' => $cMeta['label'],
                    'active' => $cMeta['type'] === \App\Scanner\Checks\CheckCatalog::ACTIVE,
                ];
            }
        }
        // Server-rendered fallback list (what the current template scans) for no-JS.
        $previewKeys = $template === \App\Scanner\Checks\ScanTemplate::CUSTOM
            ? ($enabled ?? array_keys($checkMeta))
            : \App\Scanner\Checks\ScanTemplate::checksFor($template);
        $codeKeys = \App\Scanner\Checks\CheckCatalog::codeKeys();
        $repoUrlValue = old('repo_url', $site->repo_url);
        $showCodeNote = array_intersect($previewKeys, $codeKeys) !== [] && blank($repoUrlValue);
        $inputCls = 'mt-1.5 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-red-500 focus:ring-2 focus:ring-red-500/30';
    @endphp
    <div class="max-w-5xl">
        @if ($errors->any())
            <div class="mb-5 rounded-lg border border-red-800/60 bg-red-950/50 px-4 py-3 text-sm text-red-300">
                <ul class="list-inside list-disc space-y-0.5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('admin.sites.update', $site) }}"
              class="space-y-6 rounded-xl border border-red-900/30 bg-zinc-900 p-6 shadow-sm shadow-black/40">
            @csrf
            @method('PUT')

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label class="block text-sm font-medium text-zinc-300" for="name">Name</label>
                    <input id="name" name="name" value="{{ old('name', $site->name) }}" required
                           class="mt-1.5 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-red-500 focus:ring-2 focus:ring-red-500/30">
                </div>
                <div>
                    <label class="block text-sm font-medium text-zinc-300" for="primary_url">Primary URL</label>
                    <input id="primary_url" name="primary_url" type="url" value="{{ old('primary_url', $site->primary_url) }}" required
                           class="mt-1.5 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-red-500 focus:ring-2 focus:ring-red-500/30">
                </div>
                <div>
                    <label class="block text-sm font-medium text-zinc-300" for="frequency">Scan frequency</label>
                    <select id="frequency" name="frequency"
                            class="mt-1.5 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-red-500 focus:ring-2 focus:ring-red-500/30">
                        @foreach (['daily', 'weekly', 'monthly'] as $freq)
                            <option value="{{ $freq }}" @selected(old('frequency', $site->settings?->frequency ?? 'weekly') === $freq)>{{ ucfirst($freq) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex items-end">
                    <label class="inline-flex items-center gap-2 text-sm text-zinc-300">
                        <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $site->settings?->enabled ?? true))
                               class="h-4 w-4 rounded border-zinc-600 bg-zinc-950 text-red-600 focus:ring-red-500/40">
                        Scheduled scanning enabled
                    </label>
                </div>
            </div>

            <div class="border-t border-zinc-800 pt-5">
                <h2 class="mb-1 font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">Source repository</h2>
                <p class="mb-4 text-xs text-zinc-500">Needed for the Code checks. Token only for private repos.</p>

                <div class="grid gap-5 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="block text-sm font-medium text-zinc-300" for="repo_url">Repository URL</label>
                        <input id="repo_url" name="repo_url" type="url" data-repo-url placeholder="https://github.com/owner/repo.git"
                               value="{{ $repoUrlValue }}" class="{{ $inputCls }}">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-zinc-300" for="repo_branch">Branch <span class="text-zinc-500">(optional)</span></label>
                        <input id="repo_branch" name="repo_branch" value="{{ old('repo_branch', $site->repo_branch) }}" placeholder="default branch" class="{{ $inputCls }}">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-zinc-300" for="repo_username">Username <span class="text-zinc-500">(optional)</span></label>
                        <input id="repo_username" name="repo_username" value="{{ old('repo_username', $site->repo_username) }}" placeholder="x-access-token" autocomplete="off" class="{{ $inputCls }}">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-sm font-medium text-zinc-300" for="repo_token">Access token</label>
                        <input id="repo_token" name="repo_token" type="password" value="" autocomplete="new-password"
                               placeholder="{{ filled($site->repo_token) ? 'Leave blank to keep the saved token' : 'Only for private repositories' }}" class="{{ $inputCls }}">
                        @if (filled($site->repo_token))
                            <div class="mt-2 flex flex-wrap items-center gap-3 text-xs">
                                <span class="rounded bg-emerald-500/15 px-1.5 py-0.5 font-medium text-emerald-300 ring-1 ring-emerald-500/30">Token saved</span>
                                <label class="inline-flex items-center gap-2 text-zinc-400">
                                    <input type="checkbox" name="repo_token_remove" value="1"
                                           class="h-4 w-4 rounded border-zinc-600 bg-zinc-950 text-red-600 focus:ring-red-500/40">
                                    Remove saved token
                                </label>
                            </div>
                        @endif
                        <p class="mt-1.5 text-xs text-zinc-500">Changing the repository host without entering a new token removes the saved token.</p>
                    </div>
                </div>
            </div>

            <div class="border-t border-zinc-800 pt-5">
                <h2 class="mb-4 font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">Scan profile</h2>

                <div class="grid gap-6 lg:grid-cols-5"
                     data-scan-profile
                     data-template-checks='@json($tplChecks)'
                     data-check-meta='@json($checkMeta)'
                     data-code-keys='@json($codeKeys)'>

                    {{-- Left: template + custom checks --}}
                    <div class="lg:col-span-3">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-zinc-300" for="scan_template">Template</label>
                            <select id="scan_template" name="scan_template" data-template-select
                                    class="mt-1.5 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-red-500 focus:ring-2 focus:ring-red-500/30">
                                @foreach ($templates as $key => $meta)
                                    <option value="{{ $key }}" data-desc="{{ $meta['description'] }}" @selected(old('scan_template', $template) === $key)>{{ $meta['label'] }}</option>
                                @endforeach
                            </select>
                        </div>

                        <label class="mb-4 flex items-start gap-2 rounded-lg border border-amber-900/40 bg-amber-950/20 p-3 text-sm text-amber-200">
                            <input type="checkbox" name="active_scanning_authorized" value="1" @checked(old('active_scanning_authorized', $site->settings?->active_scanning_authorized ?? false))
                                   class="mt-0.5 h-4 w-4 rounded border-amber-700 bg-zinc-950 text-amber-500 focus:ring-amber-500/40">
                            <span>
                                <span class="font-semibold">Authorize active scanning</span> — I own or am permitted to actively test this site.
                                Active probes send crafted requests and run only when this is enabled <em>and</em> the domain is verified.
                            </span>
                        </label>

                        <p class="mb-3 text-xs text-zinc-500">The checks below define the <span class="font-medium text-zinc-400">Custom</span> template. Presets select checks for you; switch to Custom to pick individual checks.</p>

                        <div class="grid gap-4 sm:grid-cols-2" data-check-groups>
                            @foreach ($groups as $group => $checks)
                                <fieldset class="rounded-lg border border-zinc-800 bg-zinc-950/40 p-4 transition" data-check-fieldset>
                                    <legend class="px-1 text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ $group }}</legend>
                                    <div class="space-y-2">
                                        @foreach ($checks as $key => $meta)
                                            @php($isChecked = $enabledSet === null ? true : isset($enabledSet[$key]))
                                            <label class="flex items-start gap-2 text-sm text-zinc-300">
                                                <input type="checkbox" name="checks[]" value="{{ $key }}" @checked(old('checks') ? in_array($key, old('checks'), true) : $isChecked)
                                                       class="mt-0.5 h-4 w-4 rounded border-zinc-600 bg-zinc-950 text-red-600 focus:ring-red-500/40">
                                                <span>
                                                    {{ $meta['label'] }}
                                                    @if ($meta['type'] === \App\Scanner\Checks\CheckCatalog::ACTIVE)
                                                        <span class="ml-1 rounded bg-amber-500/15 px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide text-amber-300 ring-1 ring-amber-500/30">active</span>
                                                    @endif
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                </fieldset>
                            @endforeach
                        </div>
                    </div>

                    {{-- Right: live "will scan" preview --}}
                    <aside class="lg:col-span-2">
                        <div class="sticky top-5 rounded-lg border border-red-900/30 bg-zinc-950/60 p-4">
                            <div class="flex items-center justify-between">
                                <h3 class="font-display text-xs font-semibold uppercase tracking-wide text-zinc-100">Will scan</h3>
                                <span class="text-xs font-medium text-red-400" data-preview-count>{{ count($previewKeys) }} {{ \Illuminate\Support\Str::plural('check', count($previewKeys)) }}</span>
                            </div>
                            <p class="mt-1 text-xs text-zinc-500" data-preview-desc>{{ $templates[$template]['description'] ?? '' }}</p>
                            <ul class="mt-3 divide-y divide-zinc-800/70" data-preview-list>
                                @foreach ($previewKeys as $key)
                                    @if (isset($checkMeta[$key]))
                                        <li class="flex items-center justify-between gap-2 py-1.5 text-sm text-zinc-300">
                                            <span>{{ $checkMeta[$key]['label'] }}</span>
                                            @if ($checkMeta[$key]['active'])
                                                <span class="rounded bg-amber-500/15 px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide text-amber-300 ring-1 ring-amber-500/30">active</span>
                                            @endif
                                        </li>
                                    @endif
                                @endforeach
                            </ul>
                            <p class="mt-3 rounded border border-amber-900/40 bg-amber-950/20 px-2.5 py-2 text-xs text-amber-200 {{ $showCodeNote ? '' : 'hidden' }}" data-code-note>Code checks are skipped until a source repository is set.</p>
                        </div>
                    </aside>
                </div>
            </div>

            <div class="flex items-center gap-3 border-t border-zinc-800 pt-5">
                <button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-[0_0_14px_rgba(220,38,38,0.4)] hover:bg-red-500">Save changes</button>
                <a href="{{ route('admin.sites.index') }}" class="text-sm font-medium text-zinc-500 hover:text-zinc-300">Cancel</a>
            </div>
        </form>
    </div>
@endsection
