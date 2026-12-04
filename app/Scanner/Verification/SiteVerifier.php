<?php

declare(strict_types=1);

namespace App\Scanner\Verification;

use App\Models\Site;

class SiteVerifier
{
    public function __construct(private DnsTxtLookup $dns) {}

    /**
     * Check the site's DNS TXT record and update its verified_at stamp.
     * Success sets verified_at = now; failure clears it (so a lapsed record
     * un-verifies the site). Returns whether the site is now verified.
     */
    public function verify(Site $site): bool
    {
        $expected = $site->expectedTxtValue();
        $records = $this->dns->txtRecords($site->verificationName());

        $ok = false;
        foreach ($records as $record) {
            if (trim($record) === $expected) {
                $ok = true;
                break;
            }
        }

        $site->forceFill(['verified_at' => $ok ? now() : null])->save();

        return $ok;
    }
}
