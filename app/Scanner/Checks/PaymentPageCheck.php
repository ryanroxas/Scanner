<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Models\Scan;
use App\Scanner\Checks\Payment\CheckoutPageResolver;
use App\Scanner\Checks\Payment\PaymentPageParser;
use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;
use Illuminate\Http\Client\ConnectionException;

class PaymentPageCheck implements Check
{
    private const INVENTORY_KEY = 'payment_script_inventory';

    private const SRI_KEY = 'payment_script_sri';

    private const CSP_KEY = 'payment_page_csp';

    private const DRIFT_KEY = 'external_script_drift';

    /**
     * Findings that prove a scan actually reached and parsed the checkout page.
     *
     * Drift needs a baseline of "what was on the page last time". A scan that never
     * inventoried the page (it predates this check, or its checkout was unreachable)
     * has no inventory rows — which is NOT the same as having found zero scripts.
     * Treating absence as emptiness reports every long-standing script as newly
     * appeared, on every store, the first time this check runs.
     *
     * The unreachable-error key is deliberately excluded: it proves the check ran but
     * also proves it never saw the page.
     *
     * Known gap: a page with a strict CSP and zero third-party scripts produces none of
     * these, so it cannot anchor a baseline. A script appearing there is still reported
     * as inventory + missing-SRI, just not additionally as drift.
     */
    private const INVENTORY_EVIDENCE_KEYS = [self::INVENTORY_KEY, self::SRI_KEY, self::CSP_KEY];

    /** Scan statuses that finished far enough to have persisted findings. */
    private const BASELINE_STATUSES = ['completed', 'completed_with_errors'];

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

        // A DNS failure or timeout throws rather than returning a response. Without this
        // the genuinely-unreachable case -- the one this finding is named for -- would
        // escape to ScanRunner and surface as a generic "check failed".
        try {
            $response = $this->prober->fetch($url);
        } catch (ConnectionException $e) {
            return [new FindingData(
                $this->key(),
                Severity::Error,
                "Checkout page unreachable at {$url}",
                ['url' => $url, 'error' => $e->getMessage()],
                'checkout_unreachable',
            )];
        }

        if (! $response->successful()) {
            return [new FindingData(
                $this->key(),
                Severity::Error,
                "Checkout page unreachable at {$url}",
                ['url' => $url, 'status' => $response->status()],
                'checkout_unreachable',
            )];
        }

        // The Prober follows redirects, so classify against the page we actually landed
        // on. Comparing against the requested URL would make a store that redirects
        // /checkout to a payment host look like it loads only third-party scripts.
        $effective = $response->effectiveUri();
        $checkoutHost = $this->hostOf($effective !== null ? (string) $effective : $url);

        $firstParty = array_filter(array_map(
            fn ($h) => $this->normalizeHost((string) $h),
            (array) config('scanner.first_party_hosts', []),
        ));

        $findings = [];
        $current = [];

        foreach ($this->parser->parse($response->body()) as $script) {
            $host = $this->hostOf($script->src);
            if ($host === null || $host === $checkoutHost || in_array($host, $firstParty, true)) {
                continue; // first-party
            }

            $findings[] = new FindingData(
                self::INVENTORY_KEY,
                Severity::Info,
                "Third-party script on checkout: {$script->src}",
                ['src' => $script->src, 'integrity' => $script->integrity],
                $script->src,
            );

            $current[$script->src] = $script->integrity;

            if ($script->integrity === null) {
                $findings[] = new FindingData(
                    self::SRI_KEY,
                    Severity::Medium,
                    "Payment-page script lacks Subresource Integrity: {$script->src}",
                    ['src' => $script->src],
                    $script->src,
                );
            }
        }

        $previous = Scan::query()
            ->where('store_id', $target->storeId)
            ->whereIn('status', self::BASELINE_STATUSES)
            ->whereHas('findings', fn ($q) => $q->whereIn('check_key', self::INVENTORY_EVIDENCE_KEYS))
            ->orderByDesc('id')
            ->first();

        if ($previous !== null) {
            $previousSrcs = $previous->findings()
                ->where('check_key', self::INVENTORY_KEY)
                ->get()
                ->filter(fn ($f) => isset($f->detail['src']))
                ->mapWithKeys(fn ($f) => [$f->detail['src'] => $f->detail['integrity'] ?? null])
                ->all();

            foreach ($current as $src => $integrity) {
                $isNew = ! array_key_exists($src, $previousSrcs);
                $changed = ! $isNew && ($previousSrcs[$src] ?? null) !== $integrity;

                if ($isNew || $changed) {
                    $findings[] = new FindingData(
                        self::DRIFT_KEY,
                        Severity::High,
                        $isNew
                            ? "New third-party script appeared on checkout since last scan: {$src}"
                            : "Third-party checkout script changed (integrity differs) since last scan: {$src}",
                        ['src' => $src, 'integrity' => $integrity, 'change' => $isNew ? 'added' : 'integrity_changed'],
                        $src,
                    );
                }
            }
        }

        if ($this->cspIsWeak($response->header('Content-Security-Policy'))) {
            $findings[] = new FindingData(
                self::CSP_KEY,
                Severity::High,
                'Checkout page has a missing or permissive Content-Security-Policy',
                ['csp' => $response->header('Content-Security-Policy')],
                self::CSP_KEY,
            );
        }

        return $findings;
    }

    /** Host of a URL, normalized for comparison; null when the URL carries no host. */
    private function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? $this->normalizeHost($host) : null;
    }

    /** Hostnames are case-insensitive and may carry a fully-qualified trailing dot. */
    private function normalizeHost(string $host): ?string
    {
        $host = rtrim(strtolower(trim($host)), '.');

        return $host === '' ? null : $host;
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

        foreach (preg_split('/\s+/', trim($directive), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if ($this->sourceIsPermissive($token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A source that lets an arbitrary host — or arbitrary inline code — execute script
     * on the payment page. A bounded wildcard like *.cdn.example.com is not included:
     * it still names an operator-chosen domain.
     */
    private function sourceIsPermissive(string $token): bool
    {
        // '*' or scheme-qualified any-host, e.g. https://*
        if ($token === '*' || preg_match('#^[a-z][a-z0-9+.-]*://\*$#', $token) === 1) {
            return true;
        }

        // A bare scheme allows every host on that scheme.
        if (in_array($token, ['http:', 'https:', 'data:', 'blob:', 'filesystem:'], true)) {
            return true;
        }

        return in_array($token, ["'unsafe-inline'", "'unsafe-eval'"], true);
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
