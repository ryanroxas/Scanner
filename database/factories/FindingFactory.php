<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\Store;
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
            'store_id' => Store::factory(),
            'check_key' => 'check.'.fake()->unique()->word(),
            'severity' => Severity::Info,
            'title' => fake()->sentence(3),
            'detail' => null,
            'fingerprint' => fake()->unique()->sha1(),
        ];
    }
}
