@extends('admin.layout')
@section('title', 'Add store')
@section('heading', 'Add store')
@section('content')
    <div class="max-w-xl">
        @if ($errors->any())
            <div class="mb-5 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                <ul class="list-inside list-disc space-y-0.5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('admin.stores.store') }}"
              class="space-y-5 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            @csrf
            <div>
                <label class="block text-sm font-medium text-slate-700" for="name">Name</label>
                <input id="name" name="name" value="{{ old('name') }}" required
                       class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/30">
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700" for="primary_url">Primary URL</label>
                <input id="primary_url" name="primary_url" value="{{ old('primary_url') }}" type="url" placeholder="https://store.example" required
                       class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/30">
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700" for="frequency">Scan frequency</label>
                <select id="frequency" name="frequency"
                        class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/30">
                    @foreach (['daily', 'weekly', 'monthly'] as $freq)
                        <option value="{{ $freq }}" @selected(old('frequency', 'weekly') === $freq)>{{ ucfirst($freq) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-center gap-3 border-t border-slate-100 pt-4">
                <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500">Add store</button>
                <a href="{{ route('admin.stores.index') }}" class="text-sm font-medium text-slate-500 hover:text-slate-700">Cancel</a>
            </div>
        </form>
    </div>
@endsection
