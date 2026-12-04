@extends('admin.layout')
@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@section('content')
    @php
        // Current posture = the most recent scan per store.
        $latestPerStore = $scans->unique('store_id');
        $sum = fn ($sev) => $latestPerStore->sum(fn ($s) => (int) data_get($s->summary_counts, $sev, 0));
        $tiles = [
            ['label' => 'Stores monitored', 'value' => $latestPerStore->count(), 'tone' => 'text-slate-900'],
            ['label' => 'Total scans', 'value' => $scans->count(), 'tone' => 'text-slate-900'],
            ['label' => 'Open critical', 'value' => $sum('critical'), 'tone' => 'text-rose-600'],
            ['label' => 'Open high', 'value' => $sum('high'), 'tone' => 'text-orange-600'],
        ];
        $order = ['critical', 'high', 'medium', 'low', 'info', 'error'];
    @endphp

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach ($tiles as $tile)
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ $tile['label'] }}</div>
                <div class="mt-2 text-3xl font-semibold {{ $tile['tone'] }}">{{ $tile['value'] }}</div>
            </div>
        @endforeach
    </div>

    <div class="mt-6 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
            <h2 class="text-sm font-semibold text-slate-900">Recent scans</h2>
            <a href="{{ route('admin.stores.index') }}" class="text-sm font-medium text-indigo-600 hover:text-indigo-500">Manage stores →</a>
        </div>
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-slate-100 text-left text-xs uppercase tracking-wide text-slate-500">
                    <th class="px-5 py-2.5 font-medium">Scan</th>
                    <th class="px-5 py-2.5 font-medium">Store</th>
                    <th class="px-5 py-2.5 font-medium">Status</th>
                    <th class="px-5 py-2.5 font-medium">Trigger</th>
                    <th class="px-5 py-2.5 font-medium">Started</th>
                    <th class="px-5 py-2.5 font-medium">Findings</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($scans as $scan)
                    <tr class="hover:bg-slate-50/70">
                        <td class="px-5 py-3">
                            <a href="{{ route('admin.scans.show', $scan) }}" class="font-medium text-indigo-600 hover:text-indigo-500">#{{ $scan->id }}</a>
                        </td>
                        <td class="px-5 py-3 text-slate-700">{{ $scan->store?->name ?? '—' }}</td>
                        <td class="px-5 py-3">
                            @php $ok = $scan->status === 'completed'; $err = $scan->status === 'error'; @endphp
                            <span class="inline-flex items-center gap-1.5 text-xs font-medium
                                {{ $ok ? 'text-emerald-700' : ($err ? 'text-rose-700' : 'text-slate-500') }}">
                                <span class="h-1.5 w-1.5 rounded-full {{ $ok ? 'bg-emerald-500' : ($err ? 'bg-rose-500' : 'bg-slate-400') }}"></span>
                                {{ $scan->status }}
                            </span>
                        </td>
                        <td class="px-5 py-3 text-slate-500">{{ $scan->trigger }}</td>
                        <td class="px-5 py-3 text-slate-500">{{ $scan->started_at?->diffForHumans() ?? '—' }}</td>
                        <td class="px-5 py-3">
                            @php $counts = $scan->summary_counts ?? []; @endphp
                            @if (empty($counts))
                                <span class="text-slate-400">—</span>
                            @else
                                <div class="flex flex-wrap items-center gap-2">
                                    @foreach ($order as $sev)
                                        @if (!empty($counts[$sev]))
                                            <span class="inline-flex items-center gap-1">
                                                <x-severity-badge :severity="$sev" />
                                                <span class="text-xs font-semibold text-slate-700">{{ $counts[$sev] }}</span>
                                            </span>
                                        @endif
                                    @endforeach
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-10 text-center text-slate-500">No scans yet. Add a store to get started.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
