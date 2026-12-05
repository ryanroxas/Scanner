<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scans', function (Blueprint $t) {
            // The check keys that actually executed, so the report can tell
            // "scanned and clean" apart from "not scanned".
            $t->json('checks_run')->nullable()->after('summary_counts');
        });
    }

    public function down(): void
    {
        Schema::table('scans', function (Blueprint $t) {
            $t->dropColumn('checks_run');
        });
    }
};
