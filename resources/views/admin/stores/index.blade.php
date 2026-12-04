@extends('admin.layout')
@section('title', 'Stores')
@section('heading', 'Stores')
@section('content')
    <div class="mb-5 flex items-center justify-between">
        <p class="text-sm text-slate-500">Monitored storefronts and their scan schedule.</p>
        <a href="{{ route('admin.stores.create') }}"
           class="rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500">+ Add store</a>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-slate-100 text-left text-xs uppercase tracking-wide text-slate-500">
                    <th class="px-5 py-2.5 font-medium">Store</th>
                    <th class="px-5 py-2.5 font-medium">URL</th>
                    <th class="px-5 py-2.5 font-medium">Schedule</th>
                    <th class="px-5 py-2.5 font-medium">Next due</th>
                    <th class="px-5 py-2.5 font-medium">Scans</th>
                    <th class="px-5 py-2.5"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($stores as $store)
                    <tr class="hover:bg-slate-50/70">
                        <td class="px-5 py-3 font-medium text-slate-900">{{ $store->name }}</td>
                        <td class="px-5 py-3 text-slate-500">{{ $store->primary_url }}</td>
                        <td class="px-5 py-3">
                            <span class="capitalize text-slate-700">{{ $store->settings?->frequency ?? '—' }}</span>
                            @if ($store->settings && ! $store->settings->enabled)
                                <span class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-500">disabled</span>
                            @endif
                        </td>
                        <td class="px-5 py-3 text-slate-500">{{ $store->settings?->next_due_at?->diffForHumans() ?? '—' }}</td>
                        <td class="px-5 py-3 text-slate-700">{{ $store->scans_count }}</td>
                        <td class="px-5 py-3 text-right">
                            <form method="POST" action="{{ route('admin.stores.scan', $store) }}">
                                @csrf
                                <button type="submit" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">Run scan now</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-10 text-center text-slate-500">No stores yet. Add one to start scanning.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
