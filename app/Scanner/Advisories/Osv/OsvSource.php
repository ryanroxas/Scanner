<?php

declare(strict_types=1);

namespace App\Scanner\Advisories\Osv;

use App\Scanner\Advisories\AdvisoryData;
use App\Scanner\Advisories\AdvisorySource;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;

class OsvSource implements AdvisorySource
{
    /** OSV range types that carry comparable version bounds (not commit SHAs). */
    private const VERSION_RANGE_TYPES = ['ECOSYSTEM', 'SEMVER'];

    public function __construct(private OsvRecordSource $records) {}

    public function fetch(Ecosystem $ecosystem): iterable
    {
        foreach ($this->records->records($ecosystem) as $record) {
            // Merge every affected[] entry for the same package within one record.
            // OSV can express a package as several affected blocks / version streams;
            // they share the upsert key (source, external_id, package), so if we
            // yielded them separately the later row would overwrite the earlier and
            // silently drop ranges (missed CVE). Merge their ranges into one advisory.
            $byPackage = [];

            foreach ($record['affected'] ?? [] as $affected) {
                $osvEco = $affected['package']['ecosystem'] ?? '';
                if (Ecosystem::fromOsvName($osvEco) !== $ecosystem) {
                    continue;
                }

                $package = (string) ($affected['package']['name'] ?? '');
                if ($package === '') {
                    continue;
                }

                [$ranges, $fixedVersions] = $this->extractRanges($affected);

                if (! isset($byPackage[$package])) {
                    $byPackage[$package] = ['ranges' => [], 'fixed' => []];
                }
                $byPackage[$package]['ranges'] = array_merge($byPackage[$package]['ranges'], $ranges);
                $byPackage[$package]['fixed'] = array_merge($byPackage[$package]['fixed'], $fixedVersions);
            }

            foreach ($byPackage as $package => $data) {
                yield $this->buildAdvisory($record, $ecosystem, (string) $package, $data['ranges'], $data['fixed']);
            }
        }
    }

    /**
     * @param  array<string,mixed>  $affected
     * @return array{0: VersionRange[], 1: string[]}
     */
    private function extractRanges(array $affected): array
    {
        $ranges = [];
        $fixedVersions = [];

        foreach ($affected['ranges'] ?? [] as $range) {
            // Only ECOSYSTEM/SEMVER ranges carry version numbers. A GIT range's
            // introduced/fixed are commit SHAs; treating them as versions produces
            // phantom bounds (esp. under npm's intval coercion) and false alarms.
            if (! in_array($range['type'] ?? '', self::VERSION_RANGE_TYPES, true)) {
                continue;
            }

            $introduced = null;
            foreach ($range['events'] ?? [] as $event) {
                if (array_key_exists('introduced', $event)) {
                    $value = (string) $event['introduced'];
                    $introduced = $value === '0' ? null : $value;
                } elseif (array_key_exists('fixed', $event)) {
                    $ranges[] = new VersionRange($introduced, (string) $event['fixed']);
                    $fixedVersions[] = (string) $event['fixed'];
                    $introduced = null;
                } elseif (array_key_exists('last_affected', $event)) {
                    $ranges[] = new VersionRange($introduced, (string) $event['last_affected'], fixedInclusive: true);
                    $introduced = null;
                }
            }

            // A dangling introduced with no closing fixed/last_affected = unbounded above.
            if ($introduced !== null) {
                $ranges[] = new VersionRange($introduced, null);
            }
        }

        return [$ranges, $fixedVersions];
    }

    /**
     * @param  array<string,mixed>  $record
     * @param  VersionRange[]  $ranges
     * @param  string[]  $fixedVersions
     */
    private function buildAdvisory(array $record, Ecosystem $ecosystem, string $package, array $ranges, array $fixedVersions): AdvisoryData
    {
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
            package: $package,
            ranges: $ranges,
            fixedVersions: $fixedVersions,
            severity: $severity,
            cvss: $cvss,
            summary: $record['summary'] ?? null,
            references: $references,
            details: $record['details'] ?? null,
        );
    }
}
