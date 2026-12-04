<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\StoreTarget;

class ExposedPathsCheck implements Check
{
    /** @var array<string,Severity> */
    private const PATHS = [
        '.env' => Severity::Critical,
        '.git/HEAD' => Severity::Critical,
        '.svn/entries' => Severity::High,
        'storage/logs/laravel.log' => Severity::High,
        'composer.lock' => Severity::High,
        'phpinfo.php' => Severity::High,
    ];

    // A path that cannot legitimately exist, used to learn how the site answers
    // unknown URLs. A site that returns 200 here is a catch-all (SPA / soft-404),
    // so a 200 on a sensitive path proves nothing on its own.
    private const BASELINE_PATH = '__scanner_probe__/does-not-exist-9e3b1a.html';

    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'exposed_paths';
    }

    public function appliesTo(StoreTarget $target): bool
    {
        return true;
    }

    public function run(StoreTarget $target): array
    {
        $base = rtrim($target->url, '/');

        $baseline = $this->prober->fetch("{$base}/".self::BASELINE_PATH);
        $baselineBody = $baseline->status() === 200 ? $baseline->body() : null;

        $findings = [];

        foreach (self::PATHS as $path => $severity) {
            $response = $this->prober->fetch("{$base}/{$path}");

            if ($response->status() !== 200) {
                continue;
            }

            $body = $response->body();

            // The site served the same catch-all page it serves for a bogus URL.
            if ($this->matchesBaseline($body, $baselineBody)) {
                continue;
            }

            // The body must actually look like the sensitive file, not just be
            // "any 200". This is what rejects SPA shells and soft-404 pages.
            if (! $this->bodyMatchesPath($path, $body)) {
                continue;
            }

            $findings[] = new FindingData(
                $this->key(),
                $severity,
                "Sensitive path publicly accessible: /{$path}",
                ['path' => $path, 'status' => 200],
                $path,
            );
        }

        return $findings;
    }

    /**
     * True when the response is (near) identical to the bogus-path baseline —
     * i.e. the site returns the same shell for everything. The small tolerance
     * absorbs pages that echo the requested path into the body.
     */
    private function matchesBaseline(string $body, ?string $baselineBody): bool
    {
        if ($baselineBody === null) {
            return false;
        }

        if ($body === $baselineBody) {
            return true;
        }

        // Near-identical only counts as "the same shell" when both are HTML —
        // a short text/JSON file is never the catch-all page, however its length
        // compares. Tolerance is relative, so a real file (very different size)
        // is never mistaken for the shell.
        if (! $this->looksLikeHtml($body) || ! $this->looksLikeHtml($baselineBody)) {
            return false;
        }

        $tolerance = (int) (strlen($baselineBody) * 0.02);

        return abs(strlen($body) - strlen($baselineBody)) <= $tolerance;
    }

    /** Does the body look like the specific sensitive file we requested? */
    private function bodyMatchesPath(string $path, string $body): bool
    {
        $trimmed = ltrim($body);

        return match ($path) {
            // dotenv: KEY=VALUE lines, not an HTML page.
            '.env' => ! $this->looksLikeHtml($body)
                && (bool) preg_match('/^[A-Z][A-Z0-9_]*=/m', $body),

            // git ref file: "ref: refs/..." or a bare 40-char commit hash.
            '.git/HEAD' => str_starts_with($trimmed, 'ref:')
                || (bool) preg_match('/^[0-9a-f]{40}\b/', $trimmed),

            // svn entries: a leading format integer or an svn: marker, not HTML.
            '.svn/entries' => ! $this->looksLikeHtml($body)
                && ((bool) preg_match('/^\d+\s/', $trimmed) || str_contains($body, 'svn:')),

            // Laravel log: "[2026-12-04 12:00:00] local.ERROR: ..." or a stack trace.
            'storage/logs/laravel.log' => (bool) preg_match(
                '/\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}[^\]]*\]\s*\w+\.(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY)/i',
                $body
            ) || stripos($body, 'stack trace') !== false,

            // composer.lock: JSON carrying lock-file keys.
            'composer.lock' => $this->isComposerLock($body),

            // phpinfo(): its output is HTML, so match on its signature text.
            'phpinfo.php' => stripos($body, 'phpinfo()') !== false
                || stripos($body, '<title>phpinfo') !== false
                || (stripos($body, 'PHP Version') !== false && stripos($body, 'php.ini') !== false),

            default => false,
        };
    }

    private function isComposerLock(string $body): bool
    {
        $json = json_decode($body, true);

        return is_array($json) && (
            array_key_exists('packages', $json)
            || array_key_exists('content-hash', $json)
            || array_key_exists('_readme', $json)
        );
    }

    private function looksLikeHtml(string $body): bool
    {
        $head = strtolower(substr(ltrim($body), 0, 200));

        return str_contains($head, '<!doctype html') || str_contains($head, '<html');
    }
}
