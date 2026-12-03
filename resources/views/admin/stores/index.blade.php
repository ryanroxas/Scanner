@extends('admin.layout')
@section('title', 'Stores')
@section('content')
    <div class="mb-4 flex items-center justify-between">
        <h1 class="text-xl font-semibold">Stores</h1>
        <a href="{{ route('admin.stores.create') }}" class="rounded bg-blue-600 px-3 py-1.5 text-sm text-white">Add store</a>
    </div>
    <table class="w-full text-sm">
        <thead>
            <tr class="border-b text-left text-gray-500">
                <th class="py-2">Store</th>
                <th>URL</th>
                <th>Schedule</th>
                <th>Next due</th>
                <th>Scans</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($stores as $store)
                <tr class="border-b">
                    <td class="py-2">{{ $store->name }}</td>
                    <td class="text-gray-600">{{ $store->primary_url }}</td>
                    <td>
                        {{ $store->settings?->frequency ?? '—' }}
                        @if ($store->settings && ! $store->settings->enabled)
                            <span class="text-xs text-gray-400">(disabled)</span>
                        @endif
                    </td>
                    <td class="text-gray-600">{{ $store->settings?->next_due_at?->diffForHumans() ?? '—' }}</td>
                    <td>{{ $store->scans_count }}</td>
                    <td class="text-right">
                        <form method="POST" action="{{ route('admin.stores.scan', $store) }}">
                            @csrf
                            <button type="submit" class="rounded border px-2 py-1 text-xs hover:bg-gray-100">Run scan now</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 text-gray-500">No stores yet.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
