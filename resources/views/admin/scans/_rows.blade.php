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
@forelse ($scans as $scan)
    <tr class="cursor-pointer hover:bg-zinc-800/40" data-row-href="{{ route('admin.scans.show', $scan) }}">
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
