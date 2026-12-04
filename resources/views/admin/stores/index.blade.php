@extends('admin.layout')
@section('title', 'Stores')
@section('heading', 'Stores')
@section('content')
    <div class="mb-5 flex items-center justify-between">
        <p class="text-sm text-zinc-500">Monitored storefronts and their scan schedule.</p>
        <a href="{{ route('admin.stores.create') }}"
           class="rounded-lg bg-red-600 px-3.5 py-2 text-sm font-semibold text-white shadow-[0_0_14px_rgba(220,38,38,0.4)] hover:bg-red-500">+ Add store</a>
    </div>

    <div class="overflow-hidden rounded-xl border border-red-900/30 bg-zinc-900 shadow-sm shadow-black/40">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-zinc-800 text-left text-xs uppercase tracking-wide text-zinc-500">
                    <th class="px-5 py-2.5 font-medium">Store</th>
                    <th class="px-5 py-2.5 font-medium">URL</th>
                    <th class="px-5 py-2.5 font-medium">Schedule</th>
                    <th class="px-5 py-2.5 font-medium">Next due</th>
                    <th class="px-5 py-2.5 font-medium">Scans</th>
                    <th class="px-5 py-2.5"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-800">
                @forelse ($stores as $store)
                    <tr class="hover:bg-zinc-800/40">
                        <td class="px-5 py-3 font-medium text-zinc-100">{{ $store->name }}</td>
                        <td class="px-5 py-3 text-zinc-500">{{ $store->primary_url }}</td>
                        <td class="px-5 py-3">
                            <span class="capitalize text-zinc-300">{{ $store->settings?->frequency ?? '—' }}</span>
                            @if ($store->settings && ! $store->settings->enabled)
                                <span class="ml-1 rounded bg-zinc-800 px-1.5 py-0.5 text-xs text-zinc-400">disabled</span>
                            @endif
                        </td>
                        <td class="px-5 py-3 text-zinc-500">{{ $store->settings?->next_due_at?->diffForHumans() ?? '—' }}</td>
                        <td class="px-5 py-3 text-zinc-300">{{ $store->scans_count }}</td>
                        <td class="px-5 py-3">
                            <div class="flex items-center justify-end gap-2">
                                <form method="POST" action="{{ route('admin.stores.scan', $store) }}">
                                    @csrf
                                    <button type="submit" class="rounded-lg border border-red-900/50 px-2.5 py-1.5 text-xs font-medium text-zinc-300 hover:bg-red-950/40 hover:text-white">Run scan now</button>
                                </form>
                                <form method="POST" action="{{ route('admin.stores.destroy', $store) }}"
                                      onsubmit="return confirm({{ \Illuminate\Support\Js::from('Delete '.$store->name.' and ALL of its scans and findings? This cannot be undone.') }});">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rounded-lg border border-red-900/50 px-2.5 py-1.5 text-xs font-medium text-zinc-400 hover:bg-red-950/40 hover:text-red-300">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-10 text-center text-zinc-500">No stores yet. Add one to start scanning.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
