<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\CookieFlagsCheck;
use App\Scanner\Prober;
use App\Scanner\StoreTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CookieFlagsCheckTest extends TestCase
{
    private function runCheck(array $setCookies): array
    {
        Http::fake(['*' => Http::response('ok', 200, ['Set-Cookie' => $setCookies])]);

        return (new CookieFlagsCheck(new Prober))->run(new StoreTarget(1, 'https://a.test'));
    }

    public function test_flags_missing_flags_on_insecure_cookie(): void
    {
        $findings = $this->runCheck(['session=abc; Path=/']);
        $ids = array_map(fn ($f) => $f->identity, $findings);

        $this->assertContains('session:Secure', $ids);
        $this->assertContains('session:HttpOnly', $ids);
        $this->assertContains('session:SameSite', $ids);
    }

    public function test_no_findings_for_fully_flagged_cookie(): void
    {
        $findings = $this->runCheck(['session=abc; Path=/; Secure; HttpOnly; SameSite=Lax']);

        $this->assertSame([], $findings);
    }

    public function test_value_containing_flag_substring_is_not_mistaken_for_the_attribute(): void
    {
        $findings = $this->runCheck(['token=insecure_value; Path=/']);
        $ids = array_map(fn ($f) => $f->identity, $findings);

        $this->assertContains('token:Secure', $ids);
        $this->assertContains('token:HttpOnly', $ids);
        $this->assertContains('token:SameSite', $ids);
    }
}
