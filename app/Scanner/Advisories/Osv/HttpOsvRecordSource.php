<?php

declare(strict_types=1);

namespace App\Scanner\Advisories\Osv;

use App\Scanner\Versions\Ecosystem;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use ZipArchive;

/**
 * Real OSV ingest: downloads the per-ecosystem bulk export and yields each
 * record. This is thin network + zip glue and is intentionally NOT unit-tested
 * (same rationale as SocketCertificateFetcher) — the normalization logic that
 * matters lives in OsvSource and is covered by fixtures.
 */
class HttpOsvRecordSource implements OsvRecordSource
{
    private const BASE = 'https://osv-vulnerabilities.storage.googleapis.com';

    public function records(Ecosystem $ecosystem): iterable
    {
        $url = self::BASE.'/'.$ecosystem->osvName().'/all.zip';
        $zipPath = tempnam(sys_get_temp_dir(), 'osv').'.zip';

        $response = Http::timeout(120)->get($url);
        if (! $response->successful()) {
            throw new RuntimeException("OSV export download failed for {$ecosystem->osvName()}: HTTP {$response->status()}");
        }
        file_put_contents($zipPath, $response->body());

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException("Could not open OSV export zip for {$ecosystem->osvName()}");
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === false || ! str_ends_with($name, '.json')) {
                    continue;
                }
                $raw = $zip->getFromIndex($i);
                if ($raw === false) {
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    yield $decoded;
                }
            }
        } finally {
            $zip->close();
            @unlink($zipPath);
        }
    }
}
