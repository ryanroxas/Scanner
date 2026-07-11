<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner;

use App\Scanner\FindingData;
use App\Scanner\Severity;
use PHPUnit\Framework\TestCase;

class FindingDataTest extends TestCase
{
    public function test_holds_its_fields(): void
    {
        $f = new FindingData('security_headers', Severity::High, 'Missing HSTS', ['header' => 'HSTS'], 'hsts');

        $this->assertSame('security_headers', $f->checkKey);
        $this->assertSame(Severity::High, $f->severity);
        $this->assertSame('Missing HSTS', $f->title);
        $this->assertSame(['header' => 'HSTS'], $f->detail);
        $this->assertSame('hsts', $f->identity);
    }
}
