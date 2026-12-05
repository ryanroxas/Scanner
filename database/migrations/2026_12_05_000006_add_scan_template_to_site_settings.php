<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_scan_settings', function (Blueprint $t) {
            $t->string('scan_template')->default('custom')->after('enabled_checks');
        });

        // Preserve existing behaviour: a null profile ran every check, which is
        // the 'full' template; an explicit profile becomes 'custom'.
        DB::table('site_scan_settings')->whereNull('enabled_checks')->update(['scan_template' => 'full']);
        DB::table('site_scan_settings')->whereNotNull('enabled_checks')->update(['scan_template' => 'custom']);
    }

    public function down(): void
    {
        Schema::table('site_scan_settings', function (Blueprint $t) {
            $t->dropColumn('scan_template');
        });
    }
};
