<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Sbom\Manifest;
use App\Scanner\Sbom\ManifestProvider;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionMatcher;

abstract class SbomAuditCheck implements Check
{
    /**
     * Manifest per scan target, so appliesTo() and run() parse the lockfiles once.
     *
     * Values are wrapped in a one-element array: WeakMap treats a null value as absent.
     *
     * @var \WeakMap<SiteTarget, array{0: Manifest|null}>
     */
    private \WeakMap $memo;

    public function __construct(
        protected ManifestProvider $manifests,
        protected AdvisoryRepository $advisories,
        protected VersionMatcher $matcher,
    ) {
        $this->memo = new \WeakMap;
    }

    abstract public function key(): string;

    abstract protected function ecosystem(): Ecosystem;

    public function appliesTo(SiteTarget $target): bool
    {
        // With no manifest to read (no lockfile in a clone, nothing staged) the
        // audit did not run. Reporting it as run with zero findings would let the
        // report diff mark earlier dependency findings as "resolved" -- e.g. after
        // switching from a template that clones the repository to one that doesn't.
        return $this->manifest($target) !== null;
    }

    /**
     * @return FindingData[]
     */
    public function run(SiteTarget $target): array
    {
        $manifest = $this->manifest($target);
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

    private function manifest(SiteTarget $target): ?Manifest
    {
        if (! $this->memo->offsetExists($target)) {
            $this->memo[$target] = [$this->manifests->manifestFor($target)];
        }

        return $this->memo[$target][0];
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
