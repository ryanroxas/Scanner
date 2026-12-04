<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Site> */
class SiteFactory extends Factory
{
    protected $model = Site::class;

    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company(),
            'primary_url' => fake()->url(),
            'owner_email' => fake()->safeEmail(),
            'verified_at' => now(), // sites are verified by default in tests
        ];
    }

    /** A site that has not completed DNS ownership verification. */
    public function unverified(): static
    {
        return $this->state(fn () => ['verified_at' => null]);
    }
}
