<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_scan_settings', function (Blueprint $t) {
            // null = run every applicable check; an array = only these check keys.
            $t->json('enabled_checks')->nullable()->after('manifest_source');
        });
    }

    public function down(): void
    {
        Schema::table('site_scan_settings', function (Blueprint $t) {
            $t->dropColumn('enabled_checks');
        });
    }
};
