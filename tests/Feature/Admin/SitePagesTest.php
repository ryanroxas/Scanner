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
}
