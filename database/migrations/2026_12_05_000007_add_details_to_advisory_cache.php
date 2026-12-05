<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advisory_cache', function (Blueprint $t) {
            $t->text('details')->nullable()->after('summary');
        });
    }

    public function down(): void
    {
        Schema::table('advisory_cache', function (Blueprint $t) {
            $t->dropColumn('details');
        });
    }
};
