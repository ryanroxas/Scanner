@extends('admin.layout')
@section('title', 'Edit '.$site->name)
@section('heading', 'Edit site')
@section('content')
    @php($enabledSet = $enabled === null ? null : array_flip($enabled))
    <div class="max-w-3xl">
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
                <div class="mb-1 flex items-center justify-between">
                    <h2 class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">Scan profile</h2>
                    <span class="text-xs text-zinc-500">{{ $enabled === null ? 'All checks' : count($enabled).' checks' }}</span>
                </div>

                <div class="mb-4">
                    <label class="block text-sm font-medium text-zinc-300" for="scan_template">Template</label>
                    <select id="scan_template" name="scan_template"
                            class="mt-1.5 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-zinc-100 focus:border-red-500 focus:ring-2 focus:ring-red-500/30 sm:w-80">
                        @foreach ($templates as $key => $meta)
                            <option value="{{ $key }}" @selected(old('scan_template', $template) === $key)>{{ $meta['label'] }}</option>
                        @endforeach
                    </select>
                    <div class="mt-2 space-y-0.5 text-xs text-zinc-500">
                        @foreach ($templates as $key => $meta)
                            <p><span class="font-medium text-zinc-400">{{ $meta['label'] }}:</span> {{ $meta['description'] }}</p>
                        @endforeach
                    </div>
                </div>

                <p class="mb-4 text-xs text-zinc-500">The checks below define the <span class="font-medium text-zinc-400">Custom</span> template. Presets select checks for you; switch to Custom to pick individual checks. Active probes send crafted requests and only run on verified, authorised sites.</p>

                <label class="mb-4 flex items-start gap-2 rounded-lg border border-amber-900/40 bg-amber-950/20 p-3 text-sm text-amber-200">
                    <input type="checkbox" name="active_scanning_authorized" value="1" @checked(old('active_scanning_authorized', $site->settings?->active_scanning_authorized ?? false))
                           class="mt-0.5 h-4 w-4 rounded border-amber-700 bg-zinc-950 text-amber-500 focus:ring-amber-500/40">
                    <span>
                        <span class="font-semibold">Authorize active scanning</span> — I own or am permitted to actively test this site.
                        Active probes (open redirect, reflected-XSS, path brute-force) send crafted requests and run only when this is enabled <em>and</em> the domain is verified.
                    </span>
                </label>

                <div class="grid gap-5 sm:grid-cols-2">
                    @foreach ($groups as $group => $checks)
                        <fieldset class="rounded-lg border border-zinc-800 bg-zinc-950/40 p-4">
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

            <div class="flex items-center gap-3 border-t border-zinc-800 pt-5">
                <button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-[0_0_14px_rgba(220,38,38,0.4)] hover:bg-red-500">Save changes</button>
                <a href="{{ route('admin.sites.index') }}" class="text-sm font-medium text-zinc-500 hover:text-zinc-300">Cancel</a>
            </div>
        </form>
    </div>
@endsection
