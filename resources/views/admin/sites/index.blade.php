@extends('admin.layout')
@section('title', 'Sites')
@section('heading', 'Sites')
@section('content')
    <div class="mb-5 flex items-center justify-between">
        <p class="text-sm text-zinc-500">Monitored sites and their scan schedule.</p>
        <a href="{{ route('admin.sites.create') }}"
           class="rounded-lg bg-red-600 px-3.5 py-2 text-sm font-semibold text-white shadow-[0_0_14px_rgba(220,38,38,0.4)] hover:bg-red-500">+ Add site</a>
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-lg border border-emerald-800/40 bg-emerald-950/30 px-4 py-2.5 text-sm text-emerald-300">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="mb-4 rounded-lg border border-red-800/50 bg-red-950/40 px-4 py-2.5 text-sm text-red-300">{{ session('error') }}</div>
    @endif

    <div class="overflow-hidden rounded-xl border border-red-900/30 bg-zinc-900 shadow-sm shadow-black/40">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-zinc-800 text-left text-xs uppercase tracking-wide text-zinc-500">
                    <th class="px-5 py-2.5 font-medium">Site</th>
                    <th class="px-5 py-2.5 font-medium">URL</th>
                    <th class="px-5 py-2.5 font-medium">Status</th>
                    <th class="px-5 py-2.5 font-medium">Schedule</th>
                    <th class="px-5 py-2.5 font-medium">Next due</th>
                    <th class="px-5 py-2.5 font-medium">Scans</th>
                    <th class="px-5 py-2.5"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-800">
                @forelse ($sites as $site)
                    <tr class="hover:bg-zinc-800/40">
                        <td class="px-5 py-3 font-medium">
                            <a href="{{ route('admin.sites.show', $site) }}" class="text-zinc-100 hover:text-red-400">{{ $site->name }}</a>
                        </td>
                        <td class="px-5 py-3 text-zinc-500">{{ $site->primary_url }}</td>
                        <td class="px-5 py-3">
                            @if ($site->isVerified())
                                <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/15 px-2 py-0.5 text-xs font-medium text-emerald-300 ring-1 ring-emerald-500/30">● Verified</span>
                            @else
                                <span class="inline-flex items-center gap-1 rounded-full bg-amber-500/15 px-2 py-0.5 text-xs font-medium text-amber-300 ring-1 ring-amber-500/30">● Unverified</span>
                            @endif
                        </td>
                        <td class="px-5 py-3">
                            <span class="capitalize text-zinc-300">{{ $site->settings?->frequency ?? '—' }}</span>
                            @if ($site->settings && ! $site->settings->enabled)
                                <span class="ml-1 rounded bg-amber-500/15 px-1.5 py-0.5 text-xs font-medium text-amber-300 ring-1 ring-amber-500/30">Paused</span>
                            @endif
                            <div class="mt-0.5 text-xs text-zinc-600">{{ \App\Scanner\Checks\ScanTemplate::label($site->settings?->scan_template) }} profile</div>
                        </td>
                        <td class="px-5 py-3 text-zinc-500">{{ $site->settings?->next_due_at?->diffForHumans() ?? '—' }}</td>
                        <td class="px-5 py-3 text-zinc-300">{{ $site->scans_count }}</td>
                        <td class="px-5 py-3">
                            <div class="flex items-center justify-end gap-2">
                                <a href="{{ route('admin.sites.edit', $site) }}" class="rounded-lg border border-zinc-700 px-2.5 py-1.5 text-xs font-medium text-zinc-300 hover:bg-zinc-800 hover:text-white">Edit</a>
                                <form method="POST" action="{{ route('admin.sites.toggle-pause', $site) }}">
                                    @csrf
                                    @if ($site->settings?->enabled ?? true)
                                        <button type="submit" class="rounded-lg border border-amber-800/50 px-2.5 py-1.5 text-xs font-medium text-amber-300 hover:bg-amber-950/40 hover:text-amber-200">Pause</button>
                                    @else
                                        <button type="submit" class="rounded-lg border border-emerald-800/50 px-2.5 py-1.5 text-xs font-medium text-emerald-300 hover:bg-emerald-950/40 hover:text-emerald-200">Resume</button>
                                    @endif
                                </form>
                                @if ($site->isVerified())
                                    <form method="POST" action="{{ route('admin.sites.scan', $site) }}">
                                        @csrf
                                        <button type="submit" class="rounded-lg border border-red-900/50 px-2.5 py-1.5 text-xs font-medium text-zinc-300 hover:bg-red-950/40 hover:text-white">Run scan now</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('admin.sites.verify', $site) }}">
                                        @csrf
                                        <button type="submit" class="rounded-lg border border-emerald-800/50 px-2.5 py-1.5 text-xs font-medium text-emerald-300 hover:bg-emerald-950/40 hover:text-emerald-200">Verify</button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('admin.sites.destroy', $site) }}"
                                      onsubmit="return confirm({{ \Illuminate\Support\Js::from('Delete '.$site->name.' and ALL of its scans and findings? This cannot be undone.') }});">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rounded-lg border border-red-900/50 px-2.5 py-1.5 text-xs font-medium text-zinc-400 hover:bg-red-950/40 hover:text-red-300">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    @unless ($site->isVerified())
                        <tr class="bg-zinc-950/40">
                            <td colspan="7" class="px-5 py-3 text-xs text-zinc-400">
                                <p class="mb-1.5 text-zinc-500">Prove you own this domain: add the following DNS <span class="font-semibold text-zinc-300">TXT</span> record, then click <span class="font-semibold text-emerald-300">Verify</span>. Scanning stays disabled until it resolves.</p>
                                <div class="flex flex-wrap gap-x-8 gap-y-1 font-mono">
                                    <span><span class="text-zinc-600">name&nbsp;&nbsp;</span>{{ $site->verificationName() }}</span>
                                    <span><span class="text-zinc-600">type&nbsp;&nbsp;</span>TXT</span>
                                    <span><span class="text-zinc-600">value&nbsp;</span><span class="text-zinc-200">{{ $site->expectedTxtValue() }}</span></span>
                                </div>
                            </td>
                        </tr>
                    @endunless
                @empty
                    <tr><td colspan="7" class="px-5 py-10 text-center text-zinc-500">No sites yet. Add one to start scanning.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
