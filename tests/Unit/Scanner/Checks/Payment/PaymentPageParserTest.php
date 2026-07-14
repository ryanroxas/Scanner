<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks\Payment;

use App\Scanner\Checks\Payment\PaymentPageParser;
use PHPUnit\Framework\TestCase;

class PaymentPageParserTest extends TestCase
{
    public function test_extracts_src_and_integrity_ignoring_inline(): void
    {
        $html = <<<'HTML'
        <html><head>
        <script src="https://cdn.thirdparty.com/pay.js"></script>
        <script src="https://cdn.thirdparty.com/a.js" integrity="sha384-abc"></script>
        <script>console.log('inline')</script>
        </head></html>
        HTML;

        $scripts = (new PaymentPageParser)->parse($html);

        $this->assertCount(2, $scripts);
        $this->assertSame('https://cdn.thirdparty.com/pay.js', $scripts[0]->src);
        $this->assertNull($scripts[0]->integrity);
        $this->assertSame('https://cdn.thirdparty.com/a.js', $scripts[1]->src);
        $this->assertSame('sha384-abc', $scripts[1]->integrity);
    }

    public function test_malformed_html_still_extracts_what_it_can(): void
    {
        // No <html>/<head> wrapper, a stray <body>, and an unterminated trailing tag.
        $html = '<script src="/x.js"></script><body><script src="//cdn.x.com/y.js" integrity="sha384-y">';
        $scripts = (new PaymentPageParser)->parse($html);

        $srcs = array_map(fn ($s) => $s->src, $scripts);
        $this->assertContains('/x.js', $srcs);
        $this->assertContains('//cdn.x.com/y.js', $srcs);
    }

    /**
     * An unclosed <script> swallows the rest of the document as its own raw text —
     * a browser would not execute the nested tag either, so neither do we.
     */
    public function test_script_nested_in_unclosed_script_is_not_reported(): void
    {
        $html = '<script src="/x.js"><script src="//cdn.x.com/y.js">';
        $srcs = array_map(fn ($s) => $s->src, (new PaymentPageParser)->parse($html));

        $this->assertSame(['/x.js'], $srcs);
    }

    public function test_garbage_input_does_not_throw(): void
    {
        $this->assertSame([], (new PaymentPageParser)->parse('<<>not html at all &&& <script'));
    }

    public function test_empty_input_yields_no_scripts(): void
    {
        $this->assertSame([], (new PaymentPageParser)->parse(''));
        $this->assertSame([], (new PaymentPageParser)->parse('   '));
    }
}
