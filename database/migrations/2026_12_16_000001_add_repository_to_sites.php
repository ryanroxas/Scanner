<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            $t->string('repo_url', 500)->nullable();
            $t->string('repo_branch', 200)->nullable();
            $t->string('repo_username', 100)->nullable();
            // Encrypted at rest via the model cast.
            $t->text('repo_token')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            $t->dropColumn(['repo_url', 'repo_branch', 'repo_username', 'repo_token']);
        });
    }
};
