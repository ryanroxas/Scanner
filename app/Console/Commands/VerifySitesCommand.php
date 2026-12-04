<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Site;
use App\Scanner\Verification\SiteVerifier;
use Illuminate\Console\Command;

class VerifySitesCommand extends Command
{
    protected $signature = 'scanner:verify-sites';

    protected $description = 'Re-check the DNS TXT verification for every verified site; un-verify any whose record is gone';

    public function handle(SiteVerifier $verifier): int
    {
        $checked = 0;
        $lost = 0;

        Site::query()->verified()->chunkById(200, function ($sites) use ($verifier, &$checked, &$lost) {
            foreach ($sites as $site) {
                $checked++;
                if (! $verifier->verify($site)) {
                    $lost++;
                    $this->warn("Un-verified {$site->name} ({$site->verificationName()}): TXT record missing.");
                }
            }
        });

        $this->info("Re-checked {$checked} site(s); {$lost} lost verification.");

        return self::SUCCESS;
    }
}
