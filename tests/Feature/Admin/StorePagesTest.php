<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Store;
use App\Models\User;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StorePagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_index_lists_stores_with_settings(): void
    {
        $store = Store::factory()->create(['name' => 'Listed Store']);
        $store->settings()->create(['enabled' => true, 'frequency' => 'monthly', 'next_due_at' => now()]);

        $this->get('/stores')
            ->assertOk()
            ->assertSeeText('Listed Store')
            ->assertSeeText('monthly');
    }

    public function test_store_name_is_not_injected_into_the_delete_confirm_handler(): void
    {
        Store::factory()->create(['name' => "');alert(document.cookie);//"]);

        $this->get('/stores')
            ->assertOk()
            // The raw breakout sequence must never reach the inline handler verbatim.
            ->assertDontSee("confirm('Delete ');alert(document.cookie);//", false);
    }

    public function test_create_form_renders(): void
    {
        $this->get('/stores/create')
            ->assertOk()
            ->assertSeeText('Add store');
    }

    public function test_store_creates_store_and_settings(): void
    {
        $response = $this->post('/stores', [
            'name' => 'Acme Shop',
            'primary_url' => 'https://acme.example',
            'frequency' => 'weekly',
        ]);

        $response->assertRedirect('/stores');

        $store = Store::firstWhere('name', 'Acme Shop');
        $this->assertNotNull($store);
        $this->assertSame('https://acme.example', $store->primary_url);
        $this->assertNotNull($store->settings);
        $this->assertTrue($store->settings->enabled);
        $this->assertSame('weekly', $store->settings->frequency);
        $this->assertNotNull($store->settings->next_due_at);
    }

    public function test_store_validation_rejects_missing_fields(): void
    {
        $this->post('/stores', [])
            ->assertSessionHasErrors(['name', 'primary_url']);
    }

    public function test_run_scan_dispatches_job_on_scans_queue(): void
    {
        Queue::fake();
        $store = Store::factory()->create();

        $this->post("/stores/{$store->id}/scan")
            ->assertRedirect('/scans');

        Queue::assertPushed(
            ScanStoreJob::class,
            fn (ScanStoreJob $job) => $job->store->is($store)
                && $job->trigger === 'on_demand'
                && $job->queue === 'scans',
        );
    }

    public function test_preview_route_is_removed(): void
    {
        $this->get('/preview/scan/1')->assertNotFound();
    }
}
