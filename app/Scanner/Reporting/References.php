<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Finding;

/**
 * Authoritative public references for a finding.
 *
 * Package-vulnerability findings carry a real advisory (CVE/GHSA) via the
 * Advisory relation — those get a link to the canonical vulnerability record.
 * Configuration findings (missing headers, exposed paths, TLS, payment-page
 * hardening) have no CVE; they map to the standard that defines the control:
 * CWE, the OWASP project, MDN, Mozilla, or the relevant PCI DSS requirement.
 */
class References
{
    /** @var array<string,list<array{label:string,url:string}>> */
    private const MAP = [
        'security_headers' => [
            ['label' => 'OWASP Secure Headers', 'url' => 'https://owasp.org/www-project-secure-headers/'],
            ['label' => 'CWE-693: Protection Mechanism Failure', 'url' => 'https://cwe.mitre.org/data/definitions/693.html'],
            ['label' => 'MDN: HTTP security headers', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/Security'],
        ],
        'cookie_flags' => [
            ['label' => 'CWE-614: Sensitive Cookie Without Secure', 'url' => 'https://cwe.mitre.org/data/definitions/614.html'],
            ['label' => 'CWE-1004: Sensitive Cookie Without HttpOnly', 'url' => 'https://cwe.mitre.org/data/definitions/1004.html'],
            ['label' => 'OWASP Session Management', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html'],
        ],
        'exposed_paths' => [
            ['label' => 'CWE-538: File and Directory Information Exposure', 'url' => 'https://cwe.mitre.org/data/definitions/538.html'],
            ['label' => 'CWE-527: Exposure of Version-Control Repository', 'url' => 'https://cwe.mitre.org/data/definitions/527.html'],
            ['label' => 'OWASP: Information exposure', 'url' => 'https://owasp.org/www-community/Improper_Error_Handling'],
        ],
        'tls_config' => [
            ['label' => 'Mozilla Server Side TLS', 'url' => 'https://wiki.mozilla.org/Security/Server_Side_TLS'],
            ['label' => 'CWE-326: Inadequate Encryption Strength', 'url' => 'https://cwe.mitre.org/data/definitions/326.html'],
        ],
        'payment_script_inventory' => [
            ['label' => 'PCI DSS v4 Req 6.4.3', 'url' => 'https://www.pcisecuritystandards.org/document_library/'],
            ['label' => 'OWASP: Third-Party JavaScript Management', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Third_Party_Javascript_Management_Cheat_Sheet.html'],
        ],
        'payment_script_sri' => [
            ['label' => 'MDN: Subresource Integrity', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/Security/Subresource_Integrity'],
            ['label' => 'CWE-353: Missing Integrity Check', 'url' => 'https://cwe.mitre.org/data/definitions/353.html'],
        ],
        'payment_page_csp' => [
            ['label' => 'MDN: Content-Security-Policy', 'url' => 'https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy'],
            ['label' => 'PCI DSS v4 Req 6.4.3', 'url' => 'https://www.pcisecuritystandards.org/document_library/'],
        ],
        'external_script_drift' => [
            ['label' => 'PCI DSS v4 Req 11.6.1', 'url' => 'https://www.pcisecuritystandards.org/document_library/'],
            ['label' => 'OWASP: Third-Party JavaScript Management', 'url' => 'https://cheatsheetseries.owasp.org/cheatsheets/Third_Party_Javascript_Management_Cheat_Sheet.html'],
        ],
        'composer_audit' => [
            ['label' => 'GitHub Advisory Database', 'url' => 'https://github.com/advisories'],
        ],
        'npm_audit' => [
            ['label' => 'GitHub Advisory Database', 'url' => 'https://github.com/advisories'],
        ],
    ];

    /**
     * Standard references for a check key.
     *
     * @return list<array{label:string,url:string}>
     */
    public static function for(string $checkKey): array
    {
        return self::MAP[$checkKey] ?? [];
    }

    /**
     * References for a persisted finding: the advisory's CVE/GHSA record first
     * (when the finding is a package vulnerability), otherwise the standard map.
     *
     * @return list<array{label:string,url:string}>
     */
    public static function forFinding(Finding $finding): array
    {
        if ($finding->relationLoaded('advisory')) {
            $advisory = $finding->getRelation('advisory');
        } elseif ($finding->advisory_id) {
            $advisory = $finding->advisory;
        } else {
            $advisory = null;
        }

        if ($advisory === null) {
            return self::for($finding->check_key);
        }

        $refs = [];

        if (is_string($advisory->external_id) && $advisory->external_id !== ''
            && ($url = self::advisoryUrl($advisory->external_id)) !== null) {
            $refs[] = ['label' => $advisory->external_id, 'url' => $url];
        }

        foreach ((array) ($advisory->references ?? []) as $url) {
            if (is_string($url) && str_starts_with($url, 'https://')) {
                $refs[] = ['label' => parse_url($url, PHP_URL_HOST) ?: 'advisory', 'url' => $url];
            }
        }

        return $refs !== [] ? $refs : self::for($finding->check_key);
    }

    /** Canonical public URL for a vulnerability identifier, or null if unrecognised. */
    public static function advisoryUrl(string $externalId): ?string
    {
        $id = trim($externalId);

        if (preg_match('/^CVE-\d{4}-\d+$/i', $id)) {
            return 'https://nvd.nist.gov/vuln/detail/'.strtoupper($id);
        }

        if (preg_match('/^GHSA-[0-9a-z]{4}-[0-9a-z]{4}-[0-9a-z]{4}$/i', $id)) {
            return 'https://github.com/advisories/'.$id;
        }

        return null;
    }
}
