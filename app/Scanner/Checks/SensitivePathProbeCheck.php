<?php

declare(strict_types=1);

namespace App\Scanner\Checks;

use App\Scanner\Contracts\Check;
use App\Scanner\FindingData;
use App\Scanner\Prober;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

/**
 * ACTIVE probe. A light directory/file brute-force over commonly-leaked admin,
 * backup, config and VCS paths. Uses a bogus-path baseline to ignore catch-all
 * (SPA / soft-404) responses, then reports any path that returns a distinct 200.
 */
class SensitivePathProbeCheck implements Check
{
    /** @var array<string,Severity> */
    private const PATHS = [
        '.env.local' => Severity::Critical,
        '.env.production' => Severity::Critical,
        '.env.backup' => Severity::Critical,
        '.git/config' => Severity::High,
        '.htpasswd' => Severity::High,
        '.aws/credentials' => Severity::Critical,
        'id_rsa' => Severity::Critical,
        'backup.zip' => Severity::High,
        'backup.sql' => Severity::High,
        'database.sql' => Severity::High,
        'dump.sql' => Severity::High,
        'config.php.bak' => Severity::High,
        'wp-config.php.bak' => Severity::High,
        'docker-compose.yml' => Severity::Medium,
        '.vscode/sftp.json' => Severity::High,
        'server-status' => Severity::Medium,
    ];

    private const BASELINE_PATH = '__rx_probe__/nope-7f2c9e.html';

    public function __construct(private Prober $prober) {}

    public function key(): string
    {
        return 'path_probe';
    }

    public function appliesTo(SiteTarget $target): bool
    {
        return in_array(strtolower((string) parse_url($target->url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function run(SiteTarget $target): array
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

            // Same page the site serves for any bogus URL → catch-all, not a hit.
            if ($baselineBody !== null && $this->nearlyIdentical($body, $baselineBody)) {
                continue;
            }

            $findings[] = new FindingData(
                $this->key(),
                $severity,
                "Sensitive path reachable (active probe): /{$path}",
                ['path' => $path, 'status' => 200],
                $path,
            );
        }

        return $findings;
    }

    private function nearlyIdentical(string $body, string $baselineBody): bool
    {
        if ($body === $baselineBody) {
            return true;
        }

        $tolerance = (int) (strlen($baselineBody) * 0.02);

        return abs(strlen($body) - strlen($baselineBody)) <= $tolerance;
    }
}
