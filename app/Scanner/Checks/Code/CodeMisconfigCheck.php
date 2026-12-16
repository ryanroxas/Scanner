<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Code;

use App\Scanner\FindingData;
use App\Scanner\SiteTarget;

final class CodeMisconfigCheck extends TrivyCheck
{
    public function key(): string
    {
        return 'code_misconfig';
    }

    /** @return FindingData[] */
    public function run(SiteTarget $target): array
    {
        $findings = [];
        foreach ($this->report($target)->misconfigurations() as ['target' => $file, 'item' => $m]) {
            $id = self::str($m, 'ID') !== '' ? self::str($m, 'ID') : self::str($m, 'AVDID');
            $title = self::str($m, 'Title');
            $cause = is_array($m['CauseMetadata'] ?? null) ? $m['CauseMetadata'] : [];
            $line = isset($cause['StartLine']) && is_numeric($cause['StartLine']) ? (int) $cause['StartLine'] : null;

            $findings[] = new FindingData(
                $this->key(),
                self::severityOf($m['Severity'] ?? null),
                "Misconfiguration: {$title} ({$id}) in {$file}",
                [
                    'file' => $file,
                    'line' => $line,
                    'id' => $id,
                    'title' => $title,
                    'resolution' => self::strOrNull($m, 'Resolution'),
                    'primary_url' => self::strOrNull($m, 'PrimaryURL'),
                ],
                "{$file}|{$id}|".($line ?? ''),
            );
        }

        return $findings;
    }
}
