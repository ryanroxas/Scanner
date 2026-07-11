<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Scanner\Versions\Ecosystem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdvisorySyncJob implements ShouldQueue
{
    use Queueable;

    /**
     * @param  Ecosystem[]  $ecosystems
     */
    public function __construct(
        private array $ecosystems = [Ecosystem::Composer, Ecosystem::Npm],
    ) {}

    /**
     * @param  iterable<AdvisorySource>  $sources
     * @return array<string, int|string>
     */
    public function handle(iterable $sources, AdvisoryRepository $repository): array
    {
        $outcome = [];

        foreach ($sources as $source) {
            $name = class_basename($source);

            foreach ($this->ecosystems as $ecosystem) {
                $key = "{$name}:{$ecosystem->value}";

                try {
                    $count = 0;
                    foreach ($source->fetch($ecosystem) as $advisory) {
                        $repository->upsert($advisory);
                        $count++;
                    }
                    $outcome[$key] = $count;
                } catch (Throwable $e) {
                    Log::warning('Advisory sync failed', ['source' => $name, 'ecosystem' => $ecosystem->value, 'exception' => $e]);
                    $outcome[$key] = "error: {$e->getMessage()}";
                }
            }
        }

        return $outcome;
    }
}
