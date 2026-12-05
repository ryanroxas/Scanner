@extends('admin.layout')
@section('title', 'Scans')
@section('heading', 'Scans')
@section('content')
    @php
        $order = ['critical', 'high', 'medium', 'low', 'info', 'error'];
        // status => [label, dot colour, text colour, pulse]
        $statusMap = [
            'queued' => ['Queued', 'bg-zinc-400', 'text-zinc-300', false],
            'running' => ['In progress', 'bg-sky-400', 'text-sky-300', true],
            'completed' => ['Completed', 'bg-emerald-500', 'text-emerald-400', false],
            'completed_with_errors' => ['Completed · errors', 'bg-amber-400', 'text-amber-300', false],
            'error' => ['Error', 'bg-red-500', 'text-red-400', false],
        ];
    @endphp

    <div class="overflow-hidden rounded-xl border border-red-900/30 bg-zinc-900 shadow-sm shadow-black/40">
        <div class="flex items-center justify-between border-b border-zinc-800 px-5 py-3">
            <h2 class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">All scans</h2>
            <a href="{{ route('admin.sites.index') }}" class="text-sm font-medium text-red-400 hover:text-red-300">Manage sites →</a>
        </div>
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-zinc-800 text-left text-xs uppercase tracking-wide text-zinc-500">
                    <th class="px-5 py-2.5 font-medium">Scan</th>
                    <th class="px-5 py-2.5 font-medium">Site</th>
                    <th class="px-5 py-2.5 font-medium">Status</th>
                    <th class="px-5 py-2.5 font-medium">Trigger</th>
                    <th class="px-5 py-2.5 font-medium">Started</th>
                    <th class="px-5 py-2.5 font-medium">Ended</th>
                    <th class="px-5 py-2.5 font-medium">Findings</th>
                    <th class="px-5 py-2.5"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-800">
                @forelse ($scans as $scan)
                    <tr class="hover:bg-zinc-800/40">
                        <td class="px-5 py-3">
                            <a href="{{ route('admin.scans.show', $scan) }}" class="font-mono font-medium text-red-400 hover:text-red-300">{{ $scan->public_id }}</a>
                        </td>
                        <td class="px-5 py-3 text-zinc-300">{{ $scan->site?->name }}</td>
                        <td class="px-5 py-3">
                            @php $st = $statusMap[$scan->status] ?? [$scan->status, 'bg-zinc-500', 'text-zinc-400', false]; @endphp
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-zinc-800/60 px-2 py-0.5 text-xs font-medium {{ $st[2] }}">
                                <span class="h-1.5 w-1.5 rounded-full {{ $st[1] }} {{ $st[3] ? 'animate-pulse' : '' }}"></span>
                                {{ $st[0] }}
                            </span>
                        </td>
                        <td class="px-5 py-3 text-zinc-500">{{ $scan->trigger }}</td>
                        <td class="px-5 py-3 text-zinc-500" title="{{ $scan->started_at }}">{{ $scan->started_at?->diffForHumans() ?? '—' }}</td>
                        <td class="px-5 py-3 text-zinc-500" title="{{ $scan->finished_at }}">{{ $scan->finished_at?->diffForHumans() ?? '—' }}</td>
                        <td class="px-5 py-3">
                            @php $counts = $scan->summary_counts ?? []; @endphp
                            @if (empty($counts))
                                <span class="text-zinc-600">—</span>
                            @else
                                <div class="flex flex-wrap items-center gap-2">
                                    @foreach ($order as $sev)
                                        @if (!empty($counts[$sev]))
                                            <span class="inline-flex items-center gap-1">
                                                <x-severity-badge :severity="$sev" />
                                                <span class="text-xs font-semibold text-zinc-300">{{ $counts[$sev] }}</span>
                                            </span>
                                        @endif
                                    @endforeach
                                </div>
                            @endif
                        </td>
                        <td class="px-5 py-3 text-right">
                            <form method="POST" action="{{ route('admin.scans.destroy', $scan) }}"
                                  onsubmit="return confirm('Delete scan {{ $scan->public_id }} and its findings? This cannot be undone.');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="rounded-lg border border-red-900/50 px-2.5 py-1.5 text-xs font-medium text-zinc-400 hover:bg-red-950/40 hover:text-red-300">Delete</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-5 py-10 text-center text-zinc-500">No scans yet. Add a site to get started.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
