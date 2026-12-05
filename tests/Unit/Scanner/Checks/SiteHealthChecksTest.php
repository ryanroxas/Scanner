<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Checks;

use App\Scanner\Checks\Accessibility\FormLabelCheck;
use App\Scanner\Checks\Accessibility\HeadingStructureCheck;
use App\Scanner\Checks\Accessibility\HtmlLangCheck;
use App\Scanner\Checks\Accessibility\ImageAltCheck;
use App\Scanner\Checks\Accessibility\LinkTextCheck;
use App\Scanner\Checks\BestPractice\CharsetCheck;
use App\Scanner\Checks\BestPractice\DoctypeCheck;
use App\Scanner\Checks\BestPractice\HttpsRedirectCheck;
use App\Scanner\Checks\BestPractice\ViewportMetaCheck;
use App\Scanner\Checks\Performance\CachingHeadersCheck;
use App\Scanner\Checks\Performance\DomSizeCheck;
use App\Scanner\Checks\Performance\PageWeightCheck;
use App\Scanner\Checks\Performance\RenderBlockingCheck;
use App\Scanner\Prober;
use App\Scanner\SiteTarget;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteHealthChecksTest extends TestCase
{
    private function target(): SiteTarget
    {
        return new SiteTarget(1, 'https://a.test');
    }

    private function ids(array $f): array
    {
        return array_map(fn ($x) => $x->identity, $f);
    }

    // --- Accessibility ---

    public function test_image_without_alt_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<img src="a.png"><img src="b.png" alt="ok">')]);
        $this->assertSame(['img_alt'], $this->ids((new ImageAltCheck(new Prober))->run($this->target())));
    }

    public function test_all_images_with_alt_are_clean(): void
    {
        Http::fake(['*' => Http::response('<img src="a.png" alt="ok">')]);
        $this->assertSame([], (new ImageAltCheck(new Prober))->run($this->target()));
    }

    public function test_missing_html_lang_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<html><body>hi</body></html>')]);
        $this->assertSame(['html_lang'], $this->ids((new HtmlLangCheck(new Prober))->run($this->target())));
    }

    public function test_present_html_lang_is_clean(): void
    {
        Http::fake(['*' => Http::response('<html lang="en"><body>hi</body></html>')]);
        $this->assertSame([], (new HtmlLangCheck(new Prober))->run($this->target()));
    }

    public function test_empty_link_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<a href="/x"></a><a href="/y">read</a>')]);
        $this->assertSame(['link_text'], $this->ids((new LinkTextCheck(new Prober))->run($this->target())));
    }

    public function test_unlabeled_input_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<input type="text">')]);
        $this->assertSame(['form_labels'], $this->ids((new FormLabelCheck(new Prober))->run($this->target())));
    }

    public function test_labeled_input_is_clean(): void
    {
        Http::fake(['*' => Http::response('<input type="text" id="name">')]);
        $this->assertSame([], (new FormLabelCheck(new Prober))->run($this->target()));
    }

    public function test_missing_h1_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<div>no heading</div>')]);
        $this->assertSame(['headings'], $this->ids((new HeadingStructureCheck(new Prober))->run($this->target())));
    }

    public function test_single_h1_is_clean(): void
    {
        Http::fake(['*' => Http::response('<h1>Title</h1>')]);
        $this->assertSame([], (new HeadingStructureCheck(new Prober))->run($this->target()));
    }

    // --- Performance ---

    public function test_large_page_is_flagged(): void
    {
        Http::fake(['*' => Http::response(str_repeat('<p>padding</p>', 15000))]); // ~200 KB
        $this->assertSame(['page_weight'], $this->ids((new PageWeightCheck(new Prober))->run($this->target())));
    }

    public function test_small_page_is_clean(): void
    {
        Http::fake(['*' => Http::response('<p>tiny</p>')]);
        $this->assertSame([], (new PageWeightCheck(new Prober))->run($this->target()));
    }

    public function test_large_dom_is_flagged(): void
    {
        Http::fake(['*' => Http::response(str_repeat('<div></div>', 1600))]);
        $this->assertSame(['dom_size'], $this->ids((new DomSizeCheck(new Prober))->run($this->target())));
    }

    public function test_render_blocking_resources_flagged(): void
    {
        $head = '<head>'.str_repeat('<link rel="stylesheet" href="a.css">', 5).'</head>';
        Http::fake(['*' => Http::response("<html>{$head}<body></body></html>")]);
        $this->assertSame(['render_blocking'], $this->ids((new RenderBlockingCheck(new Prober))->run($this->target())));
    }

    public function test_missing_caching_headers_flagged(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $this->assertSame(['caching'], $this->ids((new CachingHeadersCheck(new Prober))->run($this->target())));
    }

    public function test_present_caching_headers_clean(): void
    {
        Http::fake(['*' => Http::response('ok', 200, ['Cache-Control' => 'max-age=3600'])]);
        $this->assertSame([], (new CachingHeadersCheck(new Prober))->run($this->target()));
    }

    // --- Best practices ---

    public function test_http_not_redirecting_to_https_is_flagged(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]); // no redirect
        $this->assertSame(['https_redirect'], $this->ids((new HttpsRedirectCheck(new Prober))->run($this->target())));
    }

    public function test_http_redirecting_to_https_is_clean(): void
    {
        Http::fake(['*' => Http::response('', 301, ['Location' => 'https://a.test/'])]);
        $this->assertSame([], (new HttpsRedirectCheck(new Prober))->run($this->target()));
    }

    public function test_missing_viewport_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<head></head>')]);
        $this->assertSame(['viewport'], $this->ids((new ViewportMetaCheck(new Prober))->run($this->target())));
    }

    public function test_missing_charset_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<head></head>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertSame(['charset'], $this->ids((new CharsetCheck(new Prober))->run($this->target())));
    }

    public function test_present_charset_is_clean(): void
    {
        Http::fake(['*' => Http::response('<head><meta charset="utf-8"></head>')]);
        $this->assertSame([], (new CharsetCheck(new Prober))->run($this->target()));
    }

    public function test_missing_doctype_is_flagged(): void
    {
        Http::fake(['*' => Http::response('<html><body>hi</body></html>')]);
        $this->assertSame(['doctype'], $this->ids((new DoctypeCheck(new Prober))->run($this->target())));
    }

    public function test_present_doctype_is_clean(): void
    {
        Http::fake(['*' => Http::response('<!DOCTYPE html><html></html>')]);
        $this->assertSame([], (new DoctypeCheck(new Prober))->run($this->target()));
    }
}
