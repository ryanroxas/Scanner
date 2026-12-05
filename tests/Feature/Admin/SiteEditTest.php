<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_edit_page_renders_with_the_scan_profile(): void
    {
        $site = Site::factory()->create(['name' => 'Editable']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->get("/sites/{$site->id}/edit")
            ->assertOk()
            ->assertSeeText('Scan profile')
            ->assertSeeText('Security response headers')
            ->assertSeeText('Open redirect probe');
    }

    public function test_update_persists_name_url_schedule_and_profile(): void
    {
        $site = Site::factory()->create(['name' => 'Old', 'primary_url' => 'https://old.example']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => 'New Name',
            'primary_url' => 'https://new.example',
            'frequency' => 'daily',
            'scan_template' => 'custom',
            'enabled' => '1',
            'checks' => ['security_headers', 'tls_config'],
        ])->assertRedirect('/sites');

        $site->refresh();
        $this->assertSame('New Name', $site->name);
        $this->assertSame('https://new.example', $site->primary_url);
        $this->assertSame('daily', $site->settings->frequency);
        $this->assertTrue($site->settings->enabled);
        $this->assertEqualsCanonicalizing(['security_headers', 'tls_config'], $site->settings->enabled_checks);
    }

    public function test_update_persists_active_scanning_authorization(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => 'X',
            'primary_url' => 'https://x.example',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
            'active_scanning_authorized' => '1',
        ])->assertRedirect('/sites');

        $this->assertTrue($site->settings->refresh()->active_scanning_authorized);
    }

    public function test_edit_page_shows_active_scanning_authorization_toggle(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->get("/sites/{$site->id}/edit")
            ->assertOk()
            ->assertSeeText('Authorize active scanning');
    }

    public function test_edit_page_shows_the_template_selector(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'scan_template' => 'standard']);

        $this->get("/sites/{$site->id}/edit")
            ->assertOk()
            ->assertSeeText('Template')
            ->assertSeeText('Lite')
            ->assertSeeText('Full');
    }

    public function test_update_persists_a_preset_template(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'scan_template' => 'custom']);

        $this->put("/sites/{$site->id}", [
            'name' => $site->name,
            'primary_url' => $site->primary_url,
            'frequency' => 'weekly',
            'scan_template' => 'lite',
        ])->assertRedirect('/sites');

        $settings = $site->settings->refresh();
        $this->assertSame('lite', $settings->scan_template);
        $this->assertTrue($settings->runsCheck('tls_config'));
        $this->assertFalse($settings->runsCheck('dns_caa')); // lite excludes DNS checks
    }

    public function test_update_rejects_an_unknown_template(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => $site->name,
            'primary_url' => $site->primary_url,
            'frequency' => 'weekly',
            'scan_template' => 'nessus-pci-asv',
        ])->assertSessionHasErrors('scan_template');
    }

    public function test_update_rejects_unknown_check_keys(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => 'X',
            'primary_url' => 'https://x.example',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
            'checks' => ['not_a_real_check'],
        ])->assertSessionHasErrors('checks.0');
    }

    public function test_changing_the_url_host_resets_verification(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://owned.example']); // verified by factory
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);
        $this->assertTrue($site->isVerified());

        $this->put("/sites/{$site->id}", [
            'name' => $site->name,
            'primary_url' => 'https://not-owned.example',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
        ])->assertRedirect('/sites');

        $this->assertFalse($site->fresh()->isVerified());
    }

    public function test_changing_only_www_prefix_keeps_verification(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://owned.example']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => $site->name,
            'primary_url' => 'https://www.owned.example/path',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
        ])->assertRedirect('/sites');

        // Same registrable host (www stripped) — ownership proof still holds.
        $this->assertTrue($site->fresh()->isVerified());
    }

    public function test_unchecking_everything_falls_back_to_all_checks(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'enabled_checks' => ['tls_config']]);

        $this->put("/sites/{$site->id}", [
            'name' => 'X',
            'primary_url' => 'https://x.example',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
        ])->assertRedirect('/sites');

        $this->assertNull($site->settings->refresh()->enabled_checks);
    }
}
