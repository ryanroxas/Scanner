<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Models\Advisory;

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
                'references' => $advisory->references,
                'synced_at' => now(),
            ],
        );
    }
}
