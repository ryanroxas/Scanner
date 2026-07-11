<?php

declare(strict_types=1);

namespace App\Scanner\Advisories\Osv;

use App\Scanner\Advisories\AdvisoryData;
use App\Scanner\Advisories\AdvisorySource;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;

class OsvSource implements AdvisorySource
{
    public function __construct(private OsvRecordSource $records) {}

    public function fetch(Ecosystem $ecosystem): iterable
    {
        foreach ($this->records->records($ecosystem) as $record) {
            foreach ($record['affected'] ?? [] as $affected) {
                $osvEco = $affected['package']['ecosystem'] ?? '';
                if (Ecosystem::fromOsvName($osvEco) !== $ecosystem) {
                    continue;
                }

                yield $this->toAdvisory($record, $affected, $ecosystem);
            }
        }
    }

    /**
     * @param  array<string,mixed>  $record
     * @param  array<string,mixed>  $affected
     */
    private function toAdvisory(array $record, array $affected, Ecosystem $ecosystem): AdvisoryData
    {
        $ranges = [];
        $fixedVersions = [];

        foreach ($affected['ranges'] ?? [] as $range) {
            $introduced = null;
            foreach ($range['events'] ?? [] as $event) {
                if (array_key_exists('introduced', $event)) {
                    $introduced = $event['introduced'] === '0' ? null : $event['introduced'];
                } elseif (array_key_exists('fixed', $event)) {
                    $ranges[] = new VersionRange($introduced, $event['fixed']);
                    $fixedVersions[] = $event['fixed'];
                    $introduced = null;
                } elseif (array_key_exists('last_affected', $event)) {
                    $ranges[] = new VersionRange($introduced, $event['last_affected'], fixedInclusive: true);
                    $introduced = null;
                }
            }

            // An introduced with no closing fixed/last_affected = unbounded above.
            if ($introduced !== null) {
                $ranges[] = new VersionRange($introduced, null);
            }
        }

        $references = array_values(array_filter(array_map(
            fn ($ref) => $ref['url'] ?? null,
            $record['references'] ?? [],
        )));

        $severity = isset($record['database_specific']['severity'])
            ? strtolower((string) $record['database_specific']['severity'])
            : null;

        $cvss = isset($record['severity'][0]['score'])
            ? (string) $record['severity'][0]['score']
            : null;

        return new AdvisoryData(
            source: 'osv',
            externalId: (string) $record['id'],
            ecosystem: $ecosystem,
            package: (string) $affected['package']['name'],
            ranges: $ranges,
            fixedVersions: $fixedVersions,
            severity: $severity,
            cvss: $cvss,
            summary: $record['summary'] ?? null,
            references: $references,
        );
    }
}
