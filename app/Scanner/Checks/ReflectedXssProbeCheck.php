<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;
use Illuminate\Support\Str;

/**
 * ACTIVE probe. Injects a unique marker containing HTML-significant characters
 * into common query parameters; if the marker is reflected into the response
 * unescaped, the parameter is vulnerable to reflected XSS.
 */
class ReflectedXssProbeCheck implements Check
{
    private const PARAMS = ['q', 's', 'search', 'query', 'keyword', 'name', 'message', 'term'];

    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'reflected_xss';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
    {
        $base = $target->url;
        $sep = str_contains($base, '?') ? '&' : '?';
        $findings = [];

        foreach (self::PARAMS as $param) {
            // Unique token + raw angle brackets. If it comes back verbatim the
            // response did not HTML-encode our input.
            $token = 'rxss'.Str::random(6);
            $marker = $token.'"><rx>';

            $response = $this->prober->fetch($base.$sep.$param.'='.rawurlencode($marker));

            if (str_contains($response->body(), $marker)) {
                $findings[] = new FindingData(
                    $this->key(),
                    Severity::High,
                    "Reflected XSS: ?{$param} is echoed into the page without encoding",
                    ['parameter' => $param, 'marker' => $marker],
                    $param,
                );
            }
        }

        return $findings;
    }
}
