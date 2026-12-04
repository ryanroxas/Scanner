<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Scan;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Scan> */
class ScanFactory extends Factory
{
    protected $model = Scan::class;

    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'trigger' => 'on_demand',
            'status' => 'completed',
            'started_at' => now(),
            'finished_at' => now(),
            'summary_counts' => null,
        ];
    }
}
