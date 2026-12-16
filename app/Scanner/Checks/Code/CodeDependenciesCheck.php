<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Code;

use App\Scanner\FindingData;
use App\Scanner\SiteTarget;

final class CodeDependenciesCheck extends TrivyCheck
{
    public function key(): string
    {
        return 'code_dependencies';
    }

    /** @return FindingData[] */
    public function run(SiteTarget $target): array
    {
        $findings = [];
        foreach ($this->report($target)->vulnerabilities() as ['target' => $file, 'item' => $v]) {
            $pkg = self::str($v, 'PkgName');
            $installed = self::str($v, 'InstalledVersion');
            $id = self::str($v, 'VulnerabilityID');

            $findings[] = new FindingData(
                $this->key(),
                self::severityOf($v['Severity'] ?? null),
                "Vulnerable dependency: {$pkg} {$installed} ({$id})",
                [
                    'target' => $file,
                    'package' => $pkg,
                    'installed_version' => $installed,
                    'fixed_version' => self::strOrNull($v, 'FixedVersion'),
                    'vulnerability_id' => $id,
                    'title' => self::str($v, 'Title'),
                    'primary_url' => self::strOrNull($v, 'PrimaryURL'),
                ],
                "{$file}|{$pkg}|{$installed}|{$id}",
            );
        }

        return $findings;
    }
}
