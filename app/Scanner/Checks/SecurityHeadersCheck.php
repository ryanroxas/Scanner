<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;

class SecurityHeadersCheck implements Check
{
    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'security_headers';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return true;
    }

    public function run(StoreTarget $target): array
    {
        $response = $this->prober->fetch($target->url);
        $csp = $response->header('Content-Security-Policy');
        $findings = [];

        $checks = [
            ['hsts', 'Strict-Transport-Security', Severity::High, 'Missing HSTS header'],
            ['csp', 'Content-Security-Policy', Severity::High, 'Missing Content-Security-Policy header'],
            ['x_frame_options', 'X-Frame-Options', Severity::Medium, 'Missing clickjacking protection (X-Frame-Options)'],
            ['x_content_type_options', 'X-Content-Type-Options', Severity::Low, 'Missing X-Content-Type-Options: nosniff'],
            ['referrer_policy', 'Referrer-Policy', Severity::Low, 'Missing Referrer-Policy header'],
        ];

        foreach ($checks as [$identity, $header, $severity, $title]) {
            if ($identity === 'x_frame_options' && stripos($csp, 'frame-ancestors') !== false) {
                continue;
            }

            if ($response->header($header) === '') {
                $findings[] = new FindingData($this->key(), $severity, $title, ['header' => $header], $identity);
            }
        }

        return $findings;
    }
}
