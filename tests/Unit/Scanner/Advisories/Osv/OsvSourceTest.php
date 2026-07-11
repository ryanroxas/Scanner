<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Advisories\Osv;

use App\Scanner\Advisories\Osv\OsvRecordSource;
use App\Scanner\Advisories\Osv\OsvSource;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class OsvSourceTest extends TestCase
{
    private function sourceYielding(array ...$records): OsvSource
    {
        $fake = new class($records) implements OsvRecordSource
        {
            public function __construct(private array $records) {}

            public function records(Ecosystem $eco): iterable
            {
                yield from $this->records;
            }
        };

        return new OsvSource($fake);
    }

    private function composerRecord(): array
    {
        return [
            'id' => 'GHSA-abcd',
            'summary' => 'SQL injection',
            'affected' => [[
                'package' => ['ecosystem' => 'Packagist', 'name' => 'acme/orm'],
                'ranges' => [[
                    'type' => 'ECOSYSTEM',
                    'events' => [['introduced' => '0'], ['fixed' => '2.1.0']],
                ]],
            ]],
            'references' => [['type' => 'WEB', 'url' => 'https://example.test/x']],
            'database_specific' => ['severity' => 'HIGH'],
        ];
    }

    public function test_normalizes_composer_record(): void
    {
        $out = iterator_to_array($this->sourceYielding($this->composerRecord())->fetch(Ecosystem::Composer));

        $this->assertCount(1, $out);
        $adv = $out[0];
        $this->assertSame('osv', $adv->source);
        $this->assertSame('GHSA-abcd', $adv->externalId);
        $this->assertSame(Ecosystem::Composer, $adv->ecosystem);
        $this->assertSame('acme/orm', $adv->package);
        $this->assertSame('high', $adv->severity);
        $this->assertNull($adv->ranges[0]->introduced);        // "0" → null lower bound
        $this->assertSame('2.1.0', $adv->ranges[0]->fixed);
        $this->assertFalse($adv->ranges[0]->fixedInclusive);
        $this->assertSame(['2.1.0'], $adv->fixedVersions);
        $this->assertSame(['https://example.test/x'], $adv->references);
    }

    public function test_skips_affected_entries_for_other_ecosystems(): void
    {
        $npmRecord = [
            'id' => 'GHSA-npm',
            'affected' => [[
                'package' => ['ecosystem' => 'npm', 'name' => 'left-pad'],
                'ranges' => [['type' => 'SEMVER', 'events' => [['introduced' => '0'], ['last_affected' => '1.3.0']]]],
            ]],
        ];

        // Requesting Composer must ignore the npm affected entry.
        $composerOut = iterator_to_array($this->sourceYielding($npmRecord)->fetch(Ecosystem::Composer));
        $this->assertCount(0, $composerOut);

        // Requesting npm must yield it, with last_affected → inclusive fixed.
        $npmOut = iterator_to_array($this->sourceYielding($npmRecord)->fetch(Ecosystem::Npm));
        $this->assertCount(1, $npmOut);
        $this->assertSame('1.3.0', $npmOut[0]->ranges[0]->fixed);
        $this->assertTrue($npmOut[0]->ranges[0]->fixedInclusive);
    }
}
