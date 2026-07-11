<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Sbom;

use App\Scanner\Sbom\PackageLockParser;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class PackageLockParserTest extends TestCase
{
    public function test_parses_v3_packages_map_including_scoped_and_nested(): void
    {
        $json = json_encode([
            'lockfileVersion' => 3,
            'packages' => [
                '' => ['name' => 'root-app', 'version' => '1.0.0'],           // root, skipped
                'node_modules/lodash' => ['version' => '4.17.20'],
                'node_modules/@babel/core' => ['version' => '7.0.0'],
                'node_modules/a/node_modules/nested' => ['version' => '2.2.2'], // deep dep -> "nested"
                'node_modules/no-version' => ['resolved' => 'https://x'],        // skipped
            ],
        ]);

        $packages = (new PackageLockParser)->parse($json);

        $names = array_map(fn ($p) => $p->name, $packages);
        $this->assertContains('lodash', $names);
        $this->assertContains('@babel/core', $names);
        $this->assertContains('nested', $names);
        $this->assertNotContains('root-app', $names);
        $this->assertCount(3, $packages);
        $this->assertSame(Ecosystem::Npm, $packages[0]->ecosystem);
    }

    public function test_falls_back_to_v1_dependencies_recursively(): void
    {
        $json = json_encode([
            'lockfileVersion' => 1,
            'dependencies' => [
                'lodash' => ['version' => '4.17.20'],
                'chalk' => [
                    'version' => '2.4.2',
                    'dependencies' => [
                        'ansi-styles' => ['version' => '3.2.1'],
                    ],
                ],
            ],
        ]);

        $packages = (new PackageLockParser)->parse($json);
        $names = array_map(fn ($p) => $p->name, $packages);

        $this->assertContains('lodash', $names);
        $this->assertContains('chalk', $names);
        $this->assertContains('ansi-styles', $names);
        $this->assertCount(3, $packages);
    }

    public function test_non_json_yields_empty(): void
    {
        $this->assertSame([], (new PackageLockParser)->parse('nope'));
    }
}
