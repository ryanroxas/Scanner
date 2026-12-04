<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EnsureOperatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_the_operator_from_options(): void
    {
        $this->artisan('scanner:operator', [
            '--email' => 'op@scanner.local',
            '--password' => 'hunter2hunter2',
        ])->assertExitCode(0);

        $user = User::firstWhere('email', 'op@scanner.local');
        $this->assertNotNull($user);
        $this->assertTrue(Hash::check('hunter2hunter2', $user->password));
    }

    public function test_is_idempotent_and_updates_the_password(): void
    {
        $this->artisan('scanner:operator', ['--email' => 'op@scanner.local', '--password' => 'first-password']);
        $this->artisan('scanner:operator', ['--email' => 'op@scanner.local', '--password' => 'second-password'])
            ->assertExitCode(0);

        $this->assertSame(1, User::where('email', 'op@scanner.local')->count());
        $user = User::firstWhere('email', 'op@scanner.local');
        $this->assertTrue(Hash::check('second-password', $user->password));
    }

    public function test_reads_credentials_from_the_environment(): void
    {
        config(['scanner.admin_email' => 'env-op@scanner.local', 'scanner.admin_password' => 'env-password-xyz']);

        $this->artisan('scanner:operator')->assertExitCode(0);

        $this->assertNotNull(User::firstWhere('email', 'env-op@scanner.local'));
    }

    public function test_does_nothing_without_credentials(): void
    {
        config(['scanner.admin_email' => null, 'scanner.admin_password' => null]);

        $this->artisan('scanner:operator')->assertExitCode(0);

        $this->assertSame(0, User::count());
    }
}
