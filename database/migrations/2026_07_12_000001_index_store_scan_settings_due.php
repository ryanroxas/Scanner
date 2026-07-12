<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_scan_settings', function (Blueprint $table) {
            $table->index(['enabled', 'next_due_at']);
        });
    }

    public function down(): void
    {
        Schema::table('store_scan_settings', function (Blueprint $table) {
            $table->dropIndex(['enabled', 'next_due_at']);
        });
    }
};
