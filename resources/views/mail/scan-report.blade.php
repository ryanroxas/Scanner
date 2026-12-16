@php use App\Scanner\Reporting\Remediation; @endphp
<x-mail::message>
# Security scan report — {{ $data->site->name }}

Scanned **{{ $data->site->primary_url }}** on {{ optional($data->scan->finished_at)->toDayDateTimeString() ?? 'today' }}.

@foreach ($data->notes as $note)
> **{{ $note }}.** Add a source repository in the site's settings, or choose a scan template without code checks.

@endforeach
@if ($data->status === 'failed')
The scan could not complete. Please verify the site is reachable; we'll try again on the next cycle.
@elseif ($data->isClean)
## All clear ✓

No issues were detected by the passive checks in this scan.
@else
@php
    $counts = collect($data->summaryCounts)->filter(fn ($n, $sev) => $sev !== 'error');
@endphp
@if ($counts->isNotEmpty())
**Summary:** {{ $counts->map(fn ($n, $sev) => "{$n} ".ucfirst($sev))->implode(' · ') }}
@endif

@if ($data->newFindings !== [])
**New since last scan:** {{ collect($data->newFindings)->pluck('title')->implode(', ') }}
@endif
@if ($data->resolvedFindings !== [])
**Resolved since last scan:** {{ collect($data->resolvedFindings)->pluck('title')->implode(', ') }}
@endif

@foreach ($data->groupedFindings as $severity => $findings)
## {{ ucfirst($severity) }}
@foreach ($findings as $finding)
- **{{ $finding->title }}** — {{ Remediation::forFinding($finding) }}
@endforeach
@endforeach
@endif

@if ($data->advisoryStale)
> ⚠️ The vulnerability advisory data used for dependency checks is more than a few days old; results may not reflect the very latest advisories.
@endif

---

**Not assessed by this passive scan** (require authenticated or active testing):
@foreach ($data->coverageGaps as $gap)
- {{ $gap }}
@endforeach

<x-mail::subcopy>
You are receiving this because you are listed as a recipient for security scans of {{ $data->site->name }}.
</x-mail::subcopy>
</x-mail::message>
