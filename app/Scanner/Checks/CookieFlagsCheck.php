<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;

class CookieFlagsCheck implements Check
{
    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'cookie_flags';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return true;
    }

    public function run(StoreTarget $target): array
    {
        $response = $this->prober->fetch($target->url);

        // Set-Cookie can appear multiple times; normalise to an array of header lines.
        $cookies = $response->getHeader('Set-Cookie');
        $findings = [];

        foreach ($cookies as $line) {
            $name = trim(explode('=', $line, 2)[0]);
            foreach (['Secure', 'HttpOnly', 'SameSite'] as $flag) {
                if (stripos($line, $flag) === false) {
                    $findings[] = new FindingData(
                        $this->key(),
                        Severity::Medium,
                        "Cookie {$name} missing {$flag} flag",
                        ['cookie' => $name, 'flag' => $flag],
                        "{$name}:{$flag}",
                    );
                }
            }
        }

        return $findings;
    }
}
