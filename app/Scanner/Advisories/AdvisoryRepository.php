<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Models\Advisory;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;

class AdvisoryRepository
{
    public function upsert(AdvisoryData $advisory): void
    {
        Advisory::updateOrCreate(
            [
                'source' => $advisory->source,
                'external_id' => $advisory->externalId,
                'package' => $advisory->package,
            ],
            [
                'ecosystem' => $advisory->ecosystem->value,
                'affected_ranges' => array_map(
                    fn ($r) => [
                        'introduced' => $r->introduced,
                        'fixed' => $r->fixed,
                        'fixed_inclusive' => $r->fixedInclusive,
                    ],
                    $advisory->ranges,
                ),
                'fixed_versions' => $advisory->fixedVersions,
                'severity' => $advisory->severity,
                'cvss' => $advisory->cvss,
                'summary' => $advisory->summary,
                'details' => $advisory->details,
                'references' => $advisory->references,
                'synced_at' => now(),
            ],
        );
    }

    /**
     * @return CachedAdvisory[]
     */
    public function forPackage(Ecosystem $ecosystem, string $package): array
    {
        return Advisory::query()
            ->where('ecosystem', $ecosystem->value)
            ->where('package', $package)
            ->get()
            ->map(fn (Advisory $row) => new CachedAdvisory(
                id: $row->id,
                externalId: $row->external_id,
                severity: $row->severity,
                cvss: $row->cvss,
                summary: $row->summary,
                references: $row->references ?? [],
                ranges: array_map(
                    fn (array $r) => new VersionRange(
                        $r['introduced'] ?? null,
                        $r['fixed'] ?? null,
                        $r['fixed_inclusive'] ?? false,
                    ),
                    $row->affected_ranges ?? [],
                ),
                fixedVersions: $row->fixed_versions ?? [],
            ))
            ->all();
    }
}
