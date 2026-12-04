@props(['severity'])
@php
    $v = $severity instanceof \App\Scanner\Severity ? $severity->value : (string) $severity;
    $map = [
        'critical' => 'bg-red-500/15 text-red-300 ring-red-500/30',
        'high'     => 'bg-orange-500/15 text-orange-300 ring-orange-500/30',
        'medium'   => 'bg-amber-500/15 text-amber-300 ring-amber-500/30',
        'low'      => 'bg-sky-500/15 text-sky-300 ring-sky-500/30',
        'info'     => 'bg-zinc-500/15 text-zinc-300 ring-zinc-500/30',
        'error'    => 'bg-zinc-500/15 text-zinc-400 ring-zinc-500/30',
        'moderate' => 'bg-amber-500/15 text-amber-300 ring-amber-500/30',
    ];
    $cls = $map[$v] ?? $map['info'];
@endphp
<span {{ $attributes->merge(['class' => "inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold uppercase tracking-wide ring-1 ring-inset {$cls}"]) }}>{{ $v }}</span>
