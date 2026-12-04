@props(['severity'])
@php
    $v = $severity instanceof \App\Scanner\Severity ? $severity->value : (string) $severity;
    $map = [
        'critical' => 'bg-rose-50 text-rose-700 ring-rose-600/20',
        'high'     => 'bg-orange-50 text-orange-700 ring-orange-600/20',
        'medium'   => 'bg-amber-50 text-amber-700 ring-amber-600/20',
        'low'      => 'bg-sky-50 text-sky-700 ring-sky-600/20',
        'info'     => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        'error'    => 'bg-zinc-100 text-zinc-700 ring-zinc-600/20',
    ];
    $cls = $map[$v] ?? $map['info'];
@endphp
<span {{ $attributes->merge(['class' => "inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold uppercase tracking-wide ring-1 ring-inset {$cls}"]) }}>{{ $v }}</span>
