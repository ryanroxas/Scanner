<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Site;
use App\Models\User;
use App\Scanner\Scheduling\ScanSiteJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SitePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_index_lists_stores_with_settings(): void
    {
        $site = Site::factory()->create(['name' => 'Listed Site']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'monthly', 'next_due_at' => now()]);

        $this->get('/sites')
            ->assertOk()
            ->assertSeeText('Listed Site')
            ->assertSeeText('monthly');
    }

    public function test_store_name_is_not_injected_into_the_delete_confirm_handler(): void
    {
        Site::factory()->create(['name' => "');alert(document.cookie);//"]);

        $this->get('/sites')
            ->assertOk()
            // The raw breakout sequence must never reach the inline handler verbatim.
            ->assertDontSee("confirm('Delete ');alert(document.cookie);//", false);
    }

    public function test_create_form_renders(): void
    {
        $this->get('/sites/create')
            ->assertOk()
            ->assertSeeText('Add site');
    }

    public function test_store_creates_store_and_settings(): void
    {
        $response = $this->post('/sites', [
            'name' => 'Acme Shop',
            'primary_url' => 'https://acme.example',
            'frequency' => 'weekly',
        ]);

        $response->assertRedirect('/sites');

        $site = Site::firstWhere('name', 'Acme Shop');
        $this->assertNotNull($site);
        $this->assertSame('https://acme.example', $site->primary_url);
        $this->assertNotNull($site->settings);
        $this->assertTrue($site->settings->enabled);
        $this->assertSame('weekly', $site->settings->frequency);
        $this->assertNotNull($site->settings->next_due_at);
    }

    public function test_store_validation_rejects_missing_fields(): void
    {
        $this->post('/sites', [])
            ->assertSessionHasErrors(['name', 'primary_url']);
    }

    public function test_run_scan_dispatches_job_on_scans_queue(): void
    {
        Queue::fake();
        $site = Site::factory()->create();

        $this->post("/sites/{$site->id}/scan")
            ->assertRedirect('/scans');

        Queue::assertPushed(
            ScanSiteJob::class,
            fn (ScanSiteJob $job) => $job->site->is($site)
                && $job->trigger === 'on_demand'
                && $job->queue === 'scans',
        );
    }

    public function test_preview_route_is_removed(): void
    {
        $this->get('/preview/scan/1')->assertNotFound();
    }

    public function test_unverified_site_cannot_be_scanned(): void
    {
        Queue::fake();
        $site = Site::factory()->unverified()->create();

        $this->post("/sites/{$site->id}/scan")
            ->assertRedirect('/sites')
            ->assertSessionHas('error');

        Queue::assertNothingPushed();
    }

    public function test_verify_action_marks_the_site_verified_when_the_record_matches(): void
    {
        $site = Site::factory()->unverified()->create();
        $this->app->instance(
            \App\Scanner\Verification\DnsTxtLookup::class,
            new \Tests\Support\FakeDnsTxtLookup([
                $site->verificationName() => [$site->expectedTxtValue()],
            ]),
        );

        $this->post("/sites/{$site->id}/verify")
            ->assertRedirect('/sites')
            ->assertSessionHas('status');

        $this->assertTrue($site->fresh()->isVerified());
    }

    public function test_verify_action_reports_failure_when_the_record_is_missing(): void
    {
        $site = Site::factory()->unverified()->create();
        $this->app->instance(
            \App\Scanner\Verification\DnsTxtLookup::class,
            new \Tests\Support\FakeDnsTxtLookup([]),
        );

        $this->post("/sites/{$site->id}/verify")
            ->assertRedirect('/sites')
            ->assertSessionHas('error');

        $this->assertFalse($site->fresh()->isVerified());
    }

    public function test_toggle_pause_disables_then_re_enables_scheduled_scans(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'next_due_at' => now()]);

        $this->post("/sites/{$site->id}/toggle-pause")->assertRedirect('/sites');
        $this->assertFalse($site->settings->refresh()->enabled);

        $this->post("/sites/{$site->id}/toggle-pause")->assertRedirect('/sites');
        $this->assertTrue($site->settings->refresh()->enabled);
    }

    public function test_index_shows_the_txt_record_for_an_unverified_site(): void
    {
        $site = Site::factory()->unverified()->create(['primary_url' => 'https://shop.example']);

        $this->get('/sites')
            ->assertOk()
            ->assertSeeText('Unverified')
            ->assertSeeText($site->verificationName())
            ->assertSeeText($site->expectedTxtValue());
    }
}
