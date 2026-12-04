<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Site;
use App\Scanner\Severity;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Finding> */
class FindingFactory extends Factory
{
    protected $model = Finding::class;

    public function definition(): array
    {
        return [
            'scan_id' => Scan::factory(),
            'site_id' => Site::factory(),
            'check_key' => 'check.'.fake()->unique()->word(),
            'severity' => Severity::Info,
            'title' => fake()->sentence(3),
            'detail' => null,
            'fingerprint' => fake()->unique()->sha1(),
        ];
    }
}
