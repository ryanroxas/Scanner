<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Verification;

use App\Models\Site;
use App\Scanner\Verification\SiteVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeDnsTxtLookup;
use Tests\TestCase;

class SiteVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_site_gets_a_verification_token_on_create(): void
    {
        $site = Site::factory()->create();

        $this->assertNotEmpty($site->verification_token);
        $this->assertSame(40, strlen($site->verification_token));
    }

    public function test_the_verification_name_and_value_derive_from_the_host_without_www(): void
    {
        $site = Site::factory()->make([
            'primary_url' => 'https://www.CoolPinay.net/shop',
            'verification_token' => 'abc123',
        ]);

        $this->assertSame('_rx-scanner.coolpinay.net', $site->verificationName());
        $this->assertSame('rx-verify=abc123', $site->expectedTxtValue());
    }

    public function test_verifier_verifies_the_site_when_the_txt_record_matches(): void
    {
        $site = Site::factory()->unverified()->create(['primary_url' => 'https://shop.example']);
        $dns = new FakeDnsTxtLookup([
            $site->verificationName() => ['some-other-record', $site->expectedTxtValue()],
        ]);

        $verified = (new SiteVerifier($dns))->verify($site);

        $this->assertTrue($verified);
        $this->assertTrue($site->fresh()->isVerified());
    }

    public function test_verifier_fails_and_unverifies_when_the_record_is_absent(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://shop.example']); // starts verified
        $dns = new FakeDnsTxtLookup([]); // no TXT records published

        $verified = (new SiteVerifier($dns))->verify($site);

        $this->assertFalse($verified);
        $this->assertFalse($site->fresh()->isVerified());
    }
}
