<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Verification;

use App\Models\Site;
use App\Scanner\Verification\DnsTxtLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeDnsTxtLookup;
use Tests\TestCase;

class VerifySitesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_unverifies_a_site_whose_txt_record_has_disappeared(): void
    {
        $keeps = Site::factory()->create(['primary_url' => 'https://keeps.example']);
        $loses = Site::factory()->create(['primary_url' => 'https://loses.example']);

        // keeps.example still publishes its record; loses.example does not.
        $this->app->instance(DnsTxtLookup::class, new FakeDnsTxtLookup([
            $keeps->verificationName() => [$keeps->expectedTxtValue()],
        ]));

        $this->artisan('scanner:verify-sites')->assertSuccessful();

        $this->assertTrue($keeps->fresh()->isVerified());
        $this->assertFalse($loses->fresh()->isVerified());
    }
}
