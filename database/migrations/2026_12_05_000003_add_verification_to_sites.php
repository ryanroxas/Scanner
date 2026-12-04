<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            $t->string('verification_token', 40)->nullable()->after('primary_url');
            $t->timestamp('verified_at')->nullable()->after('verification_token');
        });

        // Backfill existing sites: give each a token and grandfather it as
        // verified so live scanning is not interrupted by the new gate.
        foreach (DB::table('sites')->whereNull('verification_token')->pluck('id') as $id) {
            DB::table('sites')->where('id', $id)->update([
                'verification_token' => Str::random(40),
                'verified_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            $t->dropColumn(['verification_token', 'verified_at']);
        });
    }
};
