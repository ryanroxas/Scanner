<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner;

use App\Models\SiteScanSetting;
use App\Scanner\Checks\CheckCatalog;
use Tests\TestCase;

class ScanTemplateTest extends TestCase
{
    public function test_lite_template_runs_its_subset_only(): void
    {
        $s = new SiteScanSetting(['scan_template' => 'lite']);

        $this->assertTrue($s->runsCheck('tls_config'));
        $this->assertTrue($s->runsCheck('security_headers'));
        $this->assertFalse($s->runsCheck('dns_caa'));       // not in lite
        $this->assertFalse($s->runsCheck('open_redirect')); // active, not in lite
    }

    public function test_standard_template_runs_all_passive_security_but_no_active(): void
    {
        $s = new SiteScanSetting(['scan_template' => 'standard']);

        foreach (CheckCatalog::passiveSecurityKeys() as $key) {
            $this->assertTrue($s->runsCheck($key), "standard should run passive security {$key}");
        }
        $this->assertFalse($s->runsCheck('open_redirect')); // active excluded
        $this->assertFalse($s->runsCheck('seo_title'));     // non-security excluded
    }

    public function test_seo_and_health_templates_select_the_right_checks(): void
    {
        $seo = new SiteScanSetting(['scan_template' => 'seo']);
        $this->assertTrue($seo->runsCheck('seo_title'));
        $this->assertFalse($seo->runsCheck('tls_config')); // security excluded

        $health = new SiteScanSetting(['scan_template' => 'health']);
        $this->assertTrue($health->runsCheck('seo_title'));   // non-security included
        $this->assertFalse($health->runsCheck('tls_config')); // security excluded

        $everything = new SiteScanSetting(['scan_template' => 'everything']);
        $this->assertTrue($everything->runsCheck('seo_title'));
        $this->assertTrue($everything->runsCheck('tls_config'));
    }

    public function test_full_template_includes_active_checks(): void
    {
        $s = new SiteScanSetting(['scan_template' => 'full']);

        $this->assertTrue($s->runsCheck('open_redirect'));
        $this->assertTrue($s->runsCheck('tls_config'));
    }

    public function test_dependencies_template_is_sca_only(): void
    {
        $s = new SiteScanSetting(['scan_template' => 'dependencies']);

        $this->assertTrue($s->runsCheck('composer_audit'));
        $this->assertTrue($s->runsCheck('npm_audit'));
        $this->assertFalse($s->runsCheck('security_headers'));
    }

    public function test_custom_template_uses_enabled_checks(): void
    {
        $subset = new SiteScanSetting(['scan_template' => 'custom', 'enabled_checks' => ['security_headers']]);
        $this->assertTrue($subset->runsCheck('security_headers'));
        $this->assertFalse($subset->runsCheck('tls_config'));

        $all = new SiteScanSetting(['scan_template' => 'custom', 'enabled_checks' => null]);
        $this->assertTrue($all->runsCheck('anything')); // null custom = all
    }
}
