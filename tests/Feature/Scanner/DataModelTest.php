<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\Site;
use App\Scanner\Severity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_scan_finding_relationships_and_casts(): void
    {
        $site = Site::create(['name' => 'Acme', 'primary_url' => 'https://acme.test', 'owner_email' => 'o@acme.test']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'manifest_source' => 'control_plane']);

        $scan = $site->scans()->create(['trigger' => 'on_demand', 'status' => 'running']);
        $finding = $scan->findings()->create([
            'site_id' => $site->id,
            'check_key' => 'security_headers',
            'severity' => Severity::High,
            'title' => 'Missing HSTS',
            'detail' => ['header' => 'Strict-Transport-Security'],
            'fingerprint' => 'abc123',
        ]);

        $this->assertTrue($site->settings->enabled);
        $this->assertSame('weekly', $site->settings->frequency);
        $this->assertSame(Severity::High, $finding->fresh()->severity);
        $this->assertSame(['header' => 'Strict-Transport-Security'], $finding->fresh()->detail);
        $this->assertTrue($scan->findings->contains($finding));
    }

    public function test_repo_spec_defaults_username(): void
    {
        $site = Site::create(['name' => 'A', 'primary_url' => 'https://a.test', 'owner_email' => 'o@a.test']);
        $this->assertNull($site->repoSpec());

        $site->update(['repo_url' => 'https://github.com/a/b.git', 'repo_token' => 't']);
        $spec = $site->repoSpec();
        $this->assertSame('x-access-token', $spec->username);
        $this->assertSame('t', $spec->token);
        $this->assertNull($spec->branch);
        $this->assertArrayNotHasKey('repo_token', $site->toArray());
    }
}

