<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Sbom;

use App\Scanner\Sbom\ComposerLockParser;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class ComposerLockParserTest extends TestCase
{
    public function test_parses_runtime_and_dev_packages(): void
    {
        $json = json_encode([
            'packages' => [
                ['name' => 'symfony/http-kernel', 'version' => '6.2.5'],
                ['name' => 'acme/orm', 'version' => 'v1.2.0'],
            ],
            'packages-dev' => [
                ['name' => 'phpunit/phpunit', 'version' => '11.0.0'],
            ],
        ]);

        $packages = (new ComposerLockParser())->parse($json);

        $this->assertCount(3, $packages);
        $this->assertSame(Ecosystem::Composer, $packages[0]->ecosystem);
        $this->assertSame('symfony/http-kernel', $packages[0]->name);
        $this->assertSame('6.2.5', $packages[0]->version);
        $this->assertSame('v1.2.0', $packages[1]->version);   // preserved verbatim; matcher normalizes
        $this->assertSame('phpunit/phpunit', $packages[2]->name);
    }

    public function test_ignores_entries_missing_name_or_version(): void
    {
        $json = json_encode([
            'packages' => [
                ['name' => 'acme/ok', 'version' => '1.0.0'],
                ['name' => 'acme/no-version'],
                ['version' => '9.9.9'],
            ],
        ]);

        $packages = (new ComposerLockParser())->parse($json);

        $this->assertCount(1, $packages);
        $this->assertSame('acme/ok', $packages[0]->name);
    }

    public function test_non_json_yields_empty(): void
    {
        $this->assertSame([], (new ComposerLockParser())->parse('not json {'));
        $this->assertSame([], (new ComposerLockParser())->parse(''));
    }
}
