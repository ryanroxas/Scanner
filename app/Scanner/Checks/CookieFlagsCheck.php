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
        $findings = [];

        foreach ($response->getHeader('Set-Cookie') as $line) {
            $segments = array_map('trim', explode(';', $line));
            $name = trim(explode('=', $segments[0], 2)[0]);
            $attributes = array_slice($segments, 1);

            foreach (['Secure', 'HttpOnly', 'SameSite'] as $flag) {
                if (! $this->hasAttribute($attributes, $flag)) {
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

    /**
     * A cookie attribute is either valueless (Secure, HttpOnly) or key=value
     * (SameSite=Lax). Match the attribute's name token exactly, case-insensitively,
     * so a flag substring appearing in the cookie's value can never be mistaken
     * for the attribute being present.
     *
     * @param  string[]  $attributes
     */
    private function hasAttribute(array $attributes, string $flag): bool
    {
        $flag = strtolower($flag);

        foreach ($attributes as $attribute) {
            if (strtolower(trim(explode('=', $attribute, 2)[0])) === $flag) {
                return true;
            }
        }

        return false;
    }
}
