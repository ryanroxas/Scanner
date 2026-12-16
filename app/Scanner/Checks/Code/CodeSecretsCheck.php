<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Code;

use App\Scanner\FindingData;
use App\Scanner\SiteTarget;

final class CodeSecretsCheck extends TrivyCheck
{
    public function key(): string
    {
        return 'code_secrets';
    }

    /** @return FindingData[] */
    public function run(SiteTarget $target): array
    {
        $findings = [];
        foreach ($this->report($target)->secrets() as ['target' => $file, 'item' => $s]) {
            $rule = self::str($s, 'RuleID');
            $line = self::str($s, 'StartLine');
            $title = self::str($s, 'Title');

            $findings[] = new FindingData(
                $this->key(),
                self::severityOf($s['Severity'] ?? null),
                "Secret committed: {$title} in {$file}:{$line}",
                [
                    'file' => $file,
                    'line' => isset($s['StartLine']) && is_numeric($s['StartLine']) ? (int) $s['StartLine'] : null,
                    'rule_id' => $rule,
                    'category' => self::str($s, 'Category'),
                    // Only a short prefix of the match is ever stored; never Code or the full Match.
                    'redacted' => mb_substr(self::str($s, 'Match'), 0, 4).'…',
                ],
                "{$file}|{$rule}|{$line}",
            );
        }

        return $findings;
    }
}
