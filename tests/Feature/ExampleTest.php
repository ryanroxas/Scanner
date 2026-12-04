<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The root path renders the security dashboard (when authenticated).
     */
    public function test_the_root_shows_the_dashboard(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/')->assertOk()->assertSeeText('Dashboard');
    }
}
