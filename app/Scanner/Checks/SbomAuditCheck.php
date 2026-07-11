<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionMatcher;

abstract class SbomAuditCheck implements Check
{
    public function __construct(
        protected ManifestProvider $manifests,
        protected AdvisoryRepository $advisories,
        protected VersionMatcher $matcher,
    ) {}

    abstract public function key(): string;

    abstract protected function ecosystem(): Ecosystem;

    public function appliesTo(StoreTarget $target): bool
    {
        // Always applicable in principle. A store with no manifest is handled
        // as a clean no-op inside run() (no findings) rather than skipped here,
        // so the check is never the reason a real vulnerability goes unlooked.
        return true;
    }

    /**
     * @return FindingData[]
     */
    public function run(StoreTarget $target): array
    {
        $manifest = $this->manifests->manifestFor($target);
        if ($manifest === null) {
            return [];
        }

        $findings = [];

        foreach ($manifest->packagesFor($this->ecosystem()) as $package) {
            foreach ($this->advisories->forPackage($this->ecosystem(), $package->name) as $advisory) {
                if (! $this->matcher->isAffected($this->ecosystem(), $package->version, $advisory->ranges)) {
                    continue;
                }

                $findings[] = new FindingData(
                    $this->key(),
                    $this->severityOf($advisory->severity),
                    "Vulnerable dependency: {$package->name} {$package->version} ({$advisory->externalId})",
                    [
                        'package' => $package->name,
                        'version' => $package->version,
                        'advisory' => $advisory->externalId,
                        'severity' => $advisory->severity,
                        'cvss' => $advisory->cvss,
                        'summary' => $advisory->summary,
                        'fixed_versions' => $advisory->fixedVersions,
                        'references' => $advisory->references,
                    ],
                    "{$package->name}@{$package->version}:{$advisory->externalId}",
                    $advisory->id,
                );
            }
        }

        return $findings;
    }

    private function severityOf(?string $severity): Severity
    {
        return match (strtolower((string) $severity)) {
            'critical' => Severity::Critical,
            'high' => Severity::High,
            'moderate', 'medium' => Severity::Medium,
            'low' => Severity::Low,
            'info' => Severity::Info,
            default => Severity::Medium,
        };
    }
}
