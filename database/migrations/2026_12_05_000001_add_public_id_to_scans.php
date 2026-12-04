<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Unambiguous alphabet (no 0/O/1/I/L) for human-readable scan codes. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function up(): void
    {
        Schema::table('scans', function (Blueprint $t) {
            $t->string('public_id', 6)->nullable()->after('id');
        });

        // Backfill existing scans with unique codes.
        $used = [];
        foreach (DB::table('scans')->whereNull('public_id')->pluck('id') as $id) {
            do {
                $code = $this->code();
            } while (isset($used[$code]) || DB::table('scans')->where('public_id', $code)->exists());
            $used[$code] = true;
            DB::table('scans')->where('id', $id)->update(['public_id' => $code]);
        }

        Schema::table('scans', function (Blueprint $t) {
            $t->unique('public_id');
        });
    }

    public function down(): void
    {
        Schema::table('scans', function (Blueprint $t) {
            $t->dropUnique(['public_id']);
            $t->dropColumn('public_id');
        });
    }

    private function code(): string
    {
        $out = '';
        for ($i = 0; $i < 6; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }
};
