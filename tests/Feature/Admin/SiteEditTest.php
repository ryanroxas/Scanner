<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SiteEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_edit_page_renders_with_the_scan_profile(): void
    {
        $site = Site::factory()->create(['name' => 'Editable']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->get("/sites/{$site->id}/edit")
            ->assertOk()
            ->assertSeeText('Scan profile')
            ->assertSeeText('Security response headers')
            ->assertSeeText('Open redirect probe');
    }

    public function test_update_persists_name_url_schedule_and_profile(): void
    {
        $site = Site::factory()->create(['name' => 'Old', 'primary_url' => 'https://old.example']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => 'New Name',
            'primary_url' => 'https://new.example',
            'frequency' => 'daily',
            'scan_template' => 'custom',
            'enabled' => '1',
            'checks' => ['security_headers', 'tls_config'],
        ])->assertRedirect('/sites');

        $site->refresh();
        $this->assertSame('New Name', $site->name);
        $this->assertSame('https://new.example', $site->primary_url);
        $this->assertSame('daily', $site->settings->frequency);
        $this->assertTrue($site->settings->enabled);
        $this->assertEqualsCanonicalizing(['security_headers', 'tls_config'], $site->settings->enabled_checks);
    }

    public function test_update_persists_active_scanning_authorization(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => 'X',
            'primary_url' => 'https://x.example',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
            'active_scanning_authorized' => '1',
        ])->assertRedirect('/sites');

        $this->assertTrue($site->settings->refresh()->active_scanning_authorized);
    }

    public function test_edit_page_shows_active_scanning_authorization_toggle(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->get("/sites/{$site->id}/edit")
            ->assertOk()
            ->assertSeeText('Authorize active scanning');
    }

    public function test_edit_page_shows_the_template_selector(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'scan_template' => 'standard']);

        $this->get("/sites/{$site->id}/edit")
            ->assertOk()
            ->assertSeeText('Template')
            ->assertSeeText('Lite')
            ->assertSeeText('Full');
    }

    public function test_update_persists_a_preset_template(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'scan_template' => 'custom']);

        $this->put("/sites/{$site->id}", [
            'name' => $site->name,
            'primary_url' => $site->primary_url,
            'frequency' => 'weekly',
            'scan_template' => 'lite',
        ])->assertRedirect('/sites');

        $settings = $site->settings->refresh();
        $this->assertSame('lite', $settings->scan_template);
        $this->assertTrue($settings->runsCheck('tls_config'));
        $this->assertFalse($settings->runsCheck('dns_caa')); // lite excludes DNS checks
    }

    public function test_update_rejects_an_unknown_template(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => $site->name,
            'primary_url' => $site->primary_url,
            'frequency' => 'weekly',
            'scan_template' => 'nessus-pci-asv',
        ])->assertSessionHasErrors('scan_template');
    }

    public function test_update_rejects_unknown_check_keys(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => 'X',
            'primary_url' => 'https://x.example',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
            'checks' => ['not_a_real_check'],
        ])->assertSessionHasErrors('checks.0');
    }

    public function test_changing_the_url_host_resets_verification(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://owned.example']); // verified by factory
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);
        $this->assertTrue($site->isVerified());

        $this->put("/sites/{$site->id}", [
            'name' => $site->name,
            'primary_url' => 'https://not-owned.example',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
        ])->assertRedirect('/sites');

        $this->assertFalse($site->fresh()->isVerified());
    }

    public function test_changing_only_www_prefix_keeps_verification(): void
    {
        $site = Site::factory()->create(['primary_url' => 'https://owned.example']);
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly']);

        $this->put("/sites/{$site->id}", [
            'name' => $site->name,
            'primary_url' => 'https://www.owned.example/path',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
        ])->assertRedirect('/sites');

        // Same registrable host (www stripped) — ownership proof still holds.
        $this->assertTrue($site->fresh()->isVerified());
    }

    public function test_unchecking_everything_falls_back_to_all_checks(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'enabled_checks' => ['tls_config']]);

        $this->put("/sites/{$site->id}", [
            'name' => 'X',
            'primary_url' => 'https://x.example',
            'frequency' => 'weekly',
            'scan_template' => 'custom',
        ])->assertRedirect('/sites');

        $this->assertNull($site->settings->refresh()->enabled_checks);
    }

    /** @return array<string, mixed> */
    private function base(Site $site, array $extra = []): array
    {
        return array_merge([
            'name' => $site->name,
            'primary_url' => $site->primary_url,
            'frequency' => 'weekly',
            'scan_template' => 'custom',
        ], $extra);
    }

    public function test_saves_repository_settings_and_encrypts_token(): void
    {
        $site = Site::factory()->create();

        $this->put("/sites/{$site->id}", $this->base($site, [
            'repo_url' => 'https://github.com/acme/app.git',
            'repo_branch' => 'main',
            'repo_token' => 'ghp_secrettoken',
        ]))->assertRedirect('/sites');

        $this->assertNotSame('ghp_secrettoken', DB::table('sites')->where('id', $site->id)->value('repo_token'));
        $site->refresh();
        $this->assertSame('ghp_secrettoken', $site->repo_token);
        $this->assertSame('https://github.com/acme/app.git', $site->repo_url);
        $this->assertSame('main', $site->repo_branch);
    }

    public function test_blank_token_keeps_existing_token(): void
    {
        $site = Site::factory()->create(['repo_url' => 'https://github.com/acme/app.git', 'repo_token' => 'keepme']);

        $this->put("/sites/{$site->id}", $this->base($site, [
            'repo_url' => 'https://github.com/acme/app.git',
            'repo_token' => '',
        ]))->assertRedirect('/sites');

        $this->assertSame('keepme', $site->fresh()->repo_token);
    }

    public function test_remove_token_checkbox_clears_token(): void
    {
        $site = Site::factory()->create(['repo_url' => 'https://github.com/acme/app.git', 'repo_token' => 'gone']);

        $this->put("/sites/{$site->id}", $this->base($site, [
            'repo_url' => 'https://github.com/acme/app.git',
            'repo_token_remove' => '1',
        ]))->assertRedirect('/sites');

        $this->assertNull($site->fresh()->repo_token);
    }

    public function test_clearing_repo_url_clears_branch_username_and_token(): void
    {
        $site = Site::factory()->create([
            'repo_url' => 'https://github.com/acme/app.git', 'repo_branch' => 'dev',
            'repo_username' => 'bot', 'repo_token' => 'tok',
        ]);

        $this->put("/sites/{$site->id}", $this->base($site, [
            'repo_url' => '', 'repo_branch' => 'dev', 'repo_username' => 'bot',
        ]))->assertRedirect('/sites');

        $site->refresh();
        $this->assertNull($site->repo_url);
        $this->assertNull($site->repo_branch);
        $this->assertNull($site->repo_username);
        $this->assertNull($site->repo_token);
    }

    public function test_changing_repo_host_with_blank_token_clears_token(): void
    {
        $site = Site::factory()->create(['repo_url' => 'https://github.com/acme/app.git', 'repo_token' => 'oldtok']);

        $this->put("/sites/{$site->id}", $this->base($site, [
            'repo_url' => 'https://gitlab.com/acme/app.git',
        ]))->assertRedirect('/sites');

        $site->refresh();
        $this->assertSame('https://gitlab.com/acme/app.git', $site->repo_url);
        $this->assertNull($site->repo_token);
    }

    public function test_changing_repo_host_with_new_token_stores_new_token(): void
    {
        $site = Site::factory()->create(['repo_url' => 'https://github.com/acme/app.git', 'repo_token' => 'oldtok']);

        $this->put("/sites/{$site->id}", $this->base($site, [
            'repo_url' => 'https://gitlab.com/acme/app.git',
            'repo_token' => 'newtok',
        ]))->assertRedirect('/sites');

        $this->assertSame('newtok', $site->fresh()->repo_token);
    }

    public function test_rejects_non_https_repo_url(): void
    {
        $site = Site::factory()->create();

        foreach (['http://github.com/x/y.git', 'ssh://git@x/y', 'file:///etc', 'git@github.com:x/y.git'] as $url) {
            $this->put("/sites/{$site->id}", $this->base($site, ['repo_url' => $url]))
                ->assertSessionHasErrors('repo_url');
        }
        $this->assertNull($site->fresh()->repo_url);
    }

    public function test_rejects_repo_url_with_credentials(): void
    {
        $site = Site::factory()->create();

        $this->put("/sites/{$site->id}", $this->base($site, ['repo_url' => 'https://u:tok@github.com/x.git']))
            ->assertSessionHasErrors('repo_url');

        $this->assertNull($site->fresh()->repo_url);
        $this->assertNull($site->fresh()->repo_token);
    }

    public function test_rejects_unsafe_branch(): void
    {
        $site = Site::factory()->create();

        foreach (['-upload-pack=x', 'a..b', 'main;rm'] as $branch) {
            $this->put("/sites/{$site->id}", $this->base($site, [
                'repo_url' => 'https://github.com/x/y.git', 'repo_branch' => $branch,
            ]))->assertSessionHasErrors('repo_branch');
        }
    }

    public function test_edit_page_never_renders_token(): void
    {
        $site = Site::factory()->create(['repo_url' => 'https://github.com/acme/app.git', 'repo_token' => 'ghp_supersecret123']);

        $this->get("/sites/{$site->id}/edit")
            ->assertOk()
            ->assertDontSee('ghp_supersecret123')
            ->assertSeeText('Source repository')
            ->assertSeeText('Token saved');
    }

    public function test_preview_notes_code_checks_skipped_without_repo(): void
    {
        $site = Site::factory()->create();
        $site->settings()->create(['enabled' => true, 'frequency' => 'weekly', 'scan_template' => 'custom']);

        $this->get("/sites/{$site->id}/edit")
            ->assertSeeText('Code checks are skipped until a source repository is set.');
    }

    public function test_failed_submit_does_not_flash_or_render_the_token(): void
    {
        $site = Site::factory()->create();

        $response = $this->from("/sites/{$site->id}/edit")->put("/sites/{$site->id}", $this->base($site, [
            'repo_url' => 'https://github.com/x/y.git',
            'repo_branch' => '-bad',
            'repo_token' => 'ghp_flashedsecret',
        ]));

        $response->assertSessionHasErrors('repo_branch');
        $this->assertNull(session()->getOldInput('repo_token'));
        $this->assertStringNotContainsString('ghp_flashedsecret', json_encode(session()->all()));

        $this->get("/sites/{$site->id}/edit")->assertOk()->assertDontSee('ghp_flashedsecret');
    }

    public function test_code_template_requires_a_repository(): void
    {
        $site = Site::factory()->create();

        $this->put("/sites/{$site->id}", $this->base($site, ['scan_template' => 'code', 'repo_url' => '']))
            ->assertSessionHasErrors(['repo_url' => 'This scan profile only runs repository code checks; set a repository URL or choose another template.']);

        $this->assertNotSame('code', $site->fresh()->settings?->scan_template);
    }

    public function test_custom_selection_of_only_code_checks_requires_a_repository(): void
    {
        $site = Site::factory()->create();

        $this->put("/sites/{$site->id}", $this->base($site, ['checks' => ['code_secrets', 'code_misconfig']]))
            ->assertSessionHasErrors('repo_url');
    }

    public function test_code_only_profiles_save_when_a_repository_is_set(): void
    {
        $site = Site::factory()->create();

        $this->put("/sites/{$site->id}", $this->base($site, ['scan_template' => 'code', 'repo_url' => 'https://github.com/acme/app.git']))
            ->assertSessionHasNoErrors();
        $this->put("/sites/{$site->id}", $this->base($site, ['checks' => ['code_secrets'], 'repo_url' => 'https://github.com/acme/app.git']))
            ->assertSessionHasNoErrors();
    }

    public function test_custom_selection_mixing_code_and_web_checks_does_not_require_a_repository(): void
    {
        $site = Site::factory()->create();

        $this->put("/sites/{$site->id}", $this->base($site, ['checks' => ['code_secrets', 'security_headers']]))
            ->assertSessionHasNoErrors();
        $this->put("/sites/{$site->id}", $this->base($site, ['scan_template' => 'full']))
            ->assertSessionHasNoErrors();
    }
}
