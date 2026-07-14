<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;

class PaymentPageCheck implements Check
{
    public function __construct(
        private CheckoutPageResolver $resolver,
        private Prober $prober,
        private PaymentPageParser $parser,
    ) {}

    public function key(): string
    {
        return 'payment_page';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return $this->resolver->resolve($target) !== null;
    }

    public function run(StoreTarget $target): array
    {
        $url = $this->resolver->resolve($target);
        if ($url === null) {
            return [];
        }

        $response = $this->prober->fetch($url);
        if (! $response->successful()) {
            return [new FindingData(
                $this->key(),
                Severity::Error,
                "Checkout page unreachable at {$url}",
                ['url' => $url, 'status' => $response->status()],
                'checkout_unreachable',
            )];
        }

        $checkoutHost = (string) parse_url($url, PHP_URL_HOST);
        $firstParty = (array) config('scanner.first_party_hosts', []);
        $findings = [];

        foreach ($this->parser->parse($response->body()) as $script) {
            $host = parse_url($script->src, PHP_URL_HOST) ?: null;
            if ($host === null || $host === $checkoutHost || in_array($host, $firstParty, true)) {
                continue; // first-party
            }

            $findings[] = new FindingData(
                'payment_script_inventory',
                Severity::Info,
                "Third-party script on checkout: {$script->src}",
                ['src' => $script->src, 'integrity' => $script->integrity],
                $script->src,
            );

            if ($script->integrity === null) {
                $findings[] = new FindingData(
                    'payment_script_sri',
                    Severity::Medium,
                    "Payment-page script lacks Subresource Integrity: {$script->src}",
                    ['src' => $script->src],
                    $script->src,
                );
            }
        }

        if ($this->cspIsWeak($response->header('Content-Security-Policy'))) {
            $findings[] = new FindingData(
                'payment_page_csp',
                Severity::High,
                'Checkout page has a missing or permissive Content-Security-Policy',
                ['csp' => $response->header('Content-Security-Policy')],
                'payment_page_csp',
            );
        }

        return $findings;
    }

    private function cspIsWeak(string $csp): bool
    {
        if (trim($csp) === '') {
            return true;
        }

        $lower = strtolower($csp);
        $directive = $this->directive($lower, 'script-src') ?? $this->directive($lower, 'default-src');

        if ($directive === null) {
            return true;
        }

        if (str_contains($directive, "'unsafe-inline'")) {
            return true;
        }

        return preg_match('/(^|\s)\*(\s|$)/', $directive) === 1;
    }

    private function directive(string $csp, string $name): ?string
    {
        foreach (explode(';', $csp) as $part) {
            $part = trim($part);
            if ($part === $name) {
                return '';
            }
            if (str_starts_with($part, $name.' ')) {
                return trim(substr($part, strlen($name)));
            }
        }

        return null;
    }
}
