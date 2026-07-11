<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Scanner\Advisories\AdvisoryRepository;
use App\Scanner\Advisories\AdvisorySyncJob;
use Illuminate\Console\Command;

class AdvisorySyncCommand extends Command
{
    protected $signature = 'scanner:advisory-sync';

    protected $description = 'Sync vulnerability advisories from public sources into the local cache';

    public function handle(AdvisoryRepository $repository): int
    {
        $sources = iterator_to_array(app()->tagged('scanner.advisory_sources'));

        $this->info('Syncing advisories...');
        $outcome = (new AdvisorySyncJob)->handle($sources, $repository);

        $rows = [];
        foreach ($outcome as $key => $result) {
            $rows[] = [$key, is_int($result) ? "{$result} advisories" : $result];
        }
        $this->table(['Source:Ecosystem', 'Result'], $rows);

        return self::SUCCESS;
    }
}
