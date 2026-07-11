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
        $findings = [];

        foreach (self::PATHS as $path => $severity) {
            $response = $this->prober->fetch("{$base}/{$path}");

            if ($response->status() === 200 && ! $this->looksLikeHtmlErrorPage($response->body())) {
                $findings[] = new FindingData(
                    $this->key(),
                    $severity,
                    "Sensitive path publicly accessible: /{$path}",
                    ['path' => $path, 'status' => 200],
                    $path,
                );
            }
        }

        return $findings;
    }

    private function looksLikeHtmlErrorPage(string $body): bool
    {
        return str_contains(strtolower($body), '<html')
            && str_contains(strtolower($body), 'not found');
    }
}
