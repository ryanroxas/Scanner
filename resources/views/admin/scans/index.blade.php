@extends('admin.layout')
@section('title', 'Scans')
@section('content')
    <h1 class="mb-4 text-xl font-semibold">Scans</h1>
    <table class="w-full text-sm">
        <thead>
            <tr class="border-b text-left text-gray-500">
                <th class="py-2">Scan</th>
                <th>Store</th>
                <th>Status</th>
                <th>Trigger</th>
                <th>Started</th>
                <th>Findings</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($scans as $scan)
                <tr class="border-b">
                    <td class="py-2">
                        <a href="{{ route('admin.scans.show', $scan) }}" class="text-blue-600 hover:underline">#{{ $scan->id }}</a>
                    </td>
                    <td>{{ $scan->store?->name }}</td>
                    <td>{{ $scan->status }}</td>
                    <td>{{ $scan->trigger }}</td>
                    <td>{{ $scan->started_at?->diffForHumans() }}</td>
                    <td>
                        @foreach (($scan->summary_counts ?? []) as $sev => $n)
                            <span class="mr-2 inline-block">{{ $sev }}: {{ $n }}</span>
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 text-gray-500">No scans yet.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
