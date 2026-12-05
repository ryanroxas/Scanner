@extends('admin.layout')
@section('title', 'Scans')
@section('heading', 'Scans')
@section('content')
    <div class="overflow-hidden rounded-xl border border-red-900/30 bg-zinc-900 shadow-sm shadow-black/40"
         data-scans-live data-scans-url="{{ route('admin.scans.rows') }}">
        <div class="flex items-center justify-between border-b border-zinc-800 px-5 py-3">
            <div class="flex items-center gap-3">
                <h2 class="font-display text-sm font-semibold uppercase tracking-wide text-zinc-100">All scans</h2>
                <span class="hidden items-center gap-1.5 text-xs font-medium text-emerald-400" data-scans-live-badge>
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                    Live
                </span>
            </div>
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
            <tbody class="divide-y divide-zinc-800" data-scans-body>
                @include('admin.scans._rows')
            </tbody>
        </table>
    </div>
@endsection
