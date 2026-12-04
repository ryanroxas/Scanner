<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteActionsTest extends TestCase
{
    use RefreshDatabase;

    private function scanWithFinding(): Scan
    {
        $site = Site::factory()->create();
        $scan = Scan::factory()->create(['site_id' => $site->id]);
        Finding::factory()->create(['scan_id' => $scan->id, 'site_id' => $site->id]);

        return $scan;
    }

    public function test_an_operator_can_delete_a_scan_and_its_findings(): void
    {
        $this->actingAs(User::factory()->create());
        $scan = $this->scanWithFinding();

        $this->delete(route('admin.scans.destroy', $scan))
            ->assertRedirect(route('admin.scans.index'));

        $this->assertDatabaseMissing('scans', ['id' => $scan->id]);
        $this->assertDatabaseMissing('findings', ['scan_id' => $scan->id]);
        $this->assertDatabaseHas('sites', ['id' => $scan->site_id]); // store stays
    }

    public function test_an_operator_can_delete_a_store_with_its_scans_and_findings(): void
    {
        $this->actingAs(User::factory()->create());
        $scan = $this->scanWithFinding();
        $siteId = $scan->site_id;

        $this->delete(route('admin.sites.destroy', $siteId))
            ->assertRedirect(route('admin.sites.index'));

        $this->assertDatabaseMissing('sites', ['id' => $siteId]);
        $this->assertDatabaseMissing('scans', ['id' => $scan->id]);
        $this->assertDatabaseMissing('findings', ['scan_id' => $scan->id]);
    }

    public function test_a_guest_cannot_delete_a_scan(): void
    {
        $scan = $this->scanWithFinding();

        $this->delete(route('admin.scans.destroy', $scan))->assertRedirect('/login');

        $this->assertDatabaseHas('scans', ['id' => $scan->id]);
    }

    public function test_a_guest_cannot_delete_a_store(): void
    {
        $scan = $this->scanWithFinding();

        $this->delete(route('admin.sites.destroy', $scan->site_id))->assertRedirect('/login');

        $this->assertDatabaseHas('sites', ['id' => $scan->site_id]);
    }
}
