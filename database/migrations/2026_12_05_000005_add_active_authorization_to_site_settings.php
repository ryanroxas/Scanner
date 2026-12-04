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
            // Off by default: active probes send crafted requests and must be
            // explicitly authorised per site (in addition to DNS verification).
            $t->boolean('active_scanning_authorized')->default(false)->after('enabled_checks');
        });
    }

    public function down(): void
    {
        Schema::table('site_scan_settings', function (Blueprint $t) {
            $t->dropColumn('active_scanning_authorized');
        });
    }
};
