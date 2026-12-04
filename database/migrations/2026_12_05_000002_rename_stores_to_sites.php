<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rename the store_id foreign keys first (while the parent is still
        // named "stores"), then rename the tables. SQLite ≥3.25 rewrites the
        // child FK references when the parent table is renamed.
        Schema::table('scans', fn (Blueprint $t) => $t->renameColumn('store_id', 'site_id'));
        Schema::table('findings', fn (Blueprint $t) => $t->renameColumn('store_id', 'site_id'));
        Schema::table('store_scan_settings', fn (Blueprint $t) => $t->renameColumn('store_id', 'site_id'));

        Schema::rename('store_scan_settings', 'site_scan_settings');
        Schema::rename('stores', 'sites');
    }

    public function down(): void
    {
        Schema::rename('sites', 'stores');
        Schema::rename('site_scan_settings', 'store_scan_settings');

        Schema::table('scans', fn (Blueprint $t) => $t->renameColumn('site_id', 'store_id'));
        Schema::table('findings', fn (Blueprint $t) => $t->renameColumn('site_id', 'store_id'));
        Schema::table('store_scan_settings', fn (Blueprint $t) => $t->renameColumn('site_id', 'store_id'));
    }
};
