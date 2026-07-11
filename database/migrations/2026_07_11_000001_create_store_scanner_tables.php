<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stores', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('primary_url');
            $t->string('owner_email')->nullable();
            $t->timestamps();
        });

        Schema::create('store_scan_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(true);
            $t->string('frequency')->default('weekly'); // daily|weekly|monthly
            $t->timestamp('next_due_at')->nullable();
            $t->json('recipients')->nullable();
            $t->string('manifest_source')->default('control_plane'); // control_plane|none
            $t->timestamps();
        });

        Schema::create('scans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('trigger'); // scheduled|on_demand
            $t->string('status')->default('queued');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->json('summary_counts')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
        });

        Schema::create('advisory_cache', function (Blueprint $t) {
            $t->id();
            $t->string('source');       // osv|github|nvd
            $t->string('external_id');  // CVE-…|GHSA-…|OSV id
            $t->string('ecosystem');    // composer|npm
            $t->string('package');
            $t->json('affected_ranges')->nullable();
            $t->json('fixed_versions')->nullable();
            $t->string('severity')->nullable();
            $t->string('cvss')->nullable();
            $t->text('summary')->nullable();
            $t->json('references')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            $t->unique(['source', 'external_id', 'package']);
            $t->index(['ecosystem', 'package']);
        });

        Schema::create('findings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scan_id')->constrained()->cascadeOnDelete();
            $t->foreignId('store_id')->constrained()->cascadeOnDelete();
            $t->string('check_key');
            $t->string('severity');
            $t->string('title');
            $t->json('detail')->nullable();
            $t->foreignId('advisory_id')->nullable();
            $t->string('fingerprint');
            $t->timestamp('first_seen_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index('scan_id');
            $t->index('store_id');
            $t->index('fingerprint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('findings');
        Schema::dropIfExists('advisory_cache');
        Schema::dropIfExists('scans');
        Schema::dropIfExists('store_scan_settings');
        Schema::dropIfExists('stores');
    }
};
