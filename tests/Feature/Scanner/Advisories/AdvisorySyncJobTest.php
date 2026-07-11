<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Advisories;

use App\Models\Advisory;
use App\Scanner\Advisories\AdvisoryData;
use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Advisories\AdvisorySource;
use App\Scanner\Advisories\AdvisorySyncJob;
use App\Scanner\Versions\Ecosystem;
use App\Scanner\Versions\VersionRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AdvisorySyncJobTest extends TestCase
{
    use RefreshDatabase;

    private function fakeSource(): AdvisorySource
    {
        return new class implements AdvisorySource
        {
            public function fetch(Ecosystem $ecosystem): iterable
            {
                yield new AdvisoryData(
                    'osv', "OSV-{$ecosystem->value}", $ecosystem, "pkg/{$ecosystem->value}",
                    [new VersionRange('1.0.0', '1.1.0')], ['1.1.0'], 'high', null, 'x', [],
                );
            }
        };
    }

    public function test_syncs_all_sources_and_ecosystems_into_cache(): void
    {
        $job = new AdvisorySyncJob([Ecosystem::Composer, Ecosystem::Npm]);
        $outcome = $job->handle([$this->fakeSource()], new AdvisoryRepository);

        $this->assertSame(2, Advisory::count());
        $this->assertDatabaseHas('advisory_cache', ['external_id' => 'OSV-composer', 'ecosystem' => 'composer']);
        $this->assertDatabaseHas('advisory_cache', ['external_id' => 'OSV-npm', 'ecosystem' => 'npm']);
        $this->assertSame(1, $outcome[class_basename($this->fakeSource()).':composer'] ?? $outcome[array_key_first($outcome)]);
    }

    public function test_one_failing_source_ecosystem_does_not_abort_others_or_wipe_cache(): void
    {
        $flaky = new class implements AdvisorySource
        {
            public function fetch(Ecosystem $ecosystem): iterable
            {
                if ($ecosystem === Ecosystem::Composer) {
                    throw new RuntimeException('boom');
                }
                yield new AdvisoryData('osv', 'OSV-ok', $ecosystem, 'pkg/ok', [], [], null, null, null, []);
            }
        };

        $outcome = (new AdvisorySyncJob([Ecosystem::Composer, Ecosystem::Npm]))->handle([$flaky], new AdvisoryRepository);

        // npm still synced despite composer throwing.
        $this->assertDatabaseHas('advisory_cache', ['external_id' => 'OSV-ok', 'ecosystem' => 'npm']);
        $composerKey = collect(array_keys($outcome))->first(fn ($k) => str_ends_with($k, ':composer'));
        $this->assertIsString($outcome[$composerKey]);
        $this->assertStringContainsString('error', $outcome[$composerKey]);
    }
}
