<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login_from_admin(): void
    {
        $this->get('/scans')->assertRedirect('/login');
        $this->get('/stores')->assertRedirect('/login');
    }

    public function test_login_page_renders(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSeeText('Sign in');
    }

    public function test_valid_credentials_log_in_and_reach_the_dashboard(): void
    {
        $user = User::factory()->create([
            'email' => 'operator@scanner.local',
            'password' => Hash::make('s3cret-password'),
        ]);

        $response = $this->post('/login', [
            'email' => 'operator@scanner.local',
            'password' => 's3cret-password',
        ]);

        $response->assertRedirect('/scans');
        $this->assertAuthenticatedAs($user);
    }

    public function test_invalid_credentials_are_rejected(): void
    {
        User::factory()->create([
            'email' => 'operator@scanner.local',
            'password' => Hash::make('s3cret-password'),
        ]);

        $this->from('/login')->post('/login', [
            'email' => 'operator@scanner.local',
            'password' => 'wrong',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_logout_ends_the_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/logout')->assertRedirect('/login');

        $this->assertGuest();
    }
}
