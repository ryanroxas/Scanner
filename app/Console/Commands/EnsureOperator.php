<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Upsert the single admin/operator login from options or the scanner config
 * (SCANNER_ADMIN_EMAIL / SCANNER_ADMIN_PASSWORD). Idempotent — safe to run on
 * every deploy/boot. Does nothing when no credentials are supplied.
 */
class EnsureOperator extends Command
{
    protected $signature = 'scanner:operator
        {--email= : Operator email (defaults to config scanner.admin_email)}
        {--password= : Operator password (defaults to config scanner.admin_password)}';

    protected $description = 'Create or update the admin/operator login';

    public function handle(): int
    {
        $email = (string) ($this->option('email') ?: config('scanner.admin_email'));
        $password = (string) ($this->option('password') ?: config('scanner.admin_password'));

        if ($email === '' || $password === '') {
            $this->info('No operator credentials supplied; skipping.');

            return self::SUCCESS;
        }

        $user = User::firstOrNew(['email' => $email]);
        $user->name = $user->name ?: 'Operator';
        $user->password = Hash::make($password);
        $user->email_verified_at ??= now();
        $user->save();

        $this->info("Operator login ready: {$email}");

        return self::SUCCESS;
    }
}
