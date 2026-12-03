@extends('admin.layout')
@section('title', 'Add store')
@section('content')
    <h1 class="mb-4 text-xl font-semibold">Add store</h1>

    @if ($errors->any())
        <div class="mb-4 rounded bg-red-100 px-3 py-2 text-sm text-red-800">
            <ul class="list-inside list-disc">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.stores.store') }}" class="max-w-lg space-y-4">
        @csrf
        <div>
            <label class="block text-sm font-medium" for="name">Name</label>
            <input id="name" name="name" value="{{ old('name') }}" class="mt-1 w-full rounded border px-2 py-1.5" required>
        </div>
        <div>
            <label class="block text-sm font-medium" for="primary_url">Primary URL</label>
            <input id="primary_url" name="primary_url" value="{{ old('primary_url') }}" type="url" placeholder="https://store.example" class="mt-1 w-full rounded border px-2 py-1.5" required>
        </div>
        <div>
            <label class="block text-sm font-medium" for="frequency">Scan frequency</label>
            <select id="frequency" name="frequency" class="mt-1 w-full rounded border px-2 py-1.5">
                @foreach (['daily', 'weekly', 'monthly'] as $freq)
                    <option value="{{ $freq }}" @selected(old('frequency', 'weekly') === $freq)>{{ $freq }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex gap-3">
            <button type="submit" class="rounded bg-blue-600 px-3 py-1.5 text-sm text-white">Add store</button>
            <a href="{{ route('admin.stores.index') }}" class="px-3 py-1.5 text-sm text-gray-600">Cancel</a>
        </div>
    </form>
@endsection
