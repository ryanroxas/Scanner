<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Scan;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanPublicIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_scan_gets_a_six_char_alphanumeric_public_id_on_creation(): void
    {
        $scan = Scan::factory()->create();

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $scan->public_id);
    }

    public function test_public_ids_are_unique_across_many_scans(): void
    {
        $ids = Scan::factory()->count(25)->create()->pluck('public_id');

        $this->assertCount(25, $ids->unique());
    }

    public function test_scans_are_route_bound_by_public_id_not_the_numeric_key(): void
    {
        $this->actingAs(User::factory()->create());
        $store = Store::factory()->create();
        $scan = Scan::factory()->create(['store_id' => $store->id]);

        $this->get("/scans/{$scan->public_id}")->assertOk();
        // The sequential primary key must not resolve a scan (no enumeration).
        $this->get("/scans/{$scan->id}")->assertNotFound();
    }
}
