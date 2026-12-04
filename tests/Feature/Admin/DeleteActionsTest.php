<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteActionsTest extends TestCase
{
    use RefreshDatabase;

    private function scanWithFinding(): Scan
    {
        $store = Store::factory()->create();
        $scan = Scan::factory()->create(['store_id' => $store->id]);
        Finding::factory()->create(['scan_id' => $scan->id, 'store_id' => $store->id]);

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
        $this->assertDatabaseHas('stores', ['id' => $scan->store_id]); // store stays
    }

    public function test_an_operator_can_delete_a_store_with_its_scans_and_findings(): void
    {
        $this->actingAs(User::factory()->create());
        $scan = $this->scanWithFinding();
        $storeId = $scan->store_id;

        $this->delete(route('admin.stores.destroy', $storeId))
            ->assertRedirect(route('admin.stores.index'));

        $this->assertDatabaseMissing('stores', ['id' => $storeId]);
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

        $this->delete(route('admin.stores.destroy', $scan->store_id))->assertRedirect('/login');

        $this->assertDatabaseHas('stores', ['id' => $scan->store_id]);
    }
}
