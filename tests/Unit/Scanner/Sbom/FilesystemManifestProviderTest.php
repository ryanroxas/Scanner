<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Sbom;

use App\Scanner\Sbom\ComposerLockParser;
use App\Scanner\Sbom\FilesystemManifestProvider;
use App\Scanner\Sbom\PackageLockParser;
use App\Scanner\StoreTarget;
use App\Scanner\Versions\Ecosystem;
use PHPUnit\Framework\TestCase;

class FilesystemManifestProviderTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/sbom-test-'.getmypid();
        @mkdir($this->base.'/7', 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->base.'/7/*') ?: []);
        @rmdir($this->base.'/7');
        @rmdir($this->base);
    }

    private function provider(): FilesystemManifestProvider
    {
        return new FilesystemManifestProvider(new ComposerLockParser, new PackageLockParser, $this->base);
    }

    public function test_reads_both_lockfiles_for_the_store(): void
    {
        file_put_contents($this->base.'/7/composer.lock', json_encode([
            'packages' => [['name' => 'acme/orm', 'version' => '1.2.0']],
        ]));
        file_put_contents($this->base.'/7/package-lock.json', json_encode([
            'lockfileVersion' => 3,
            'packages' => ['node_modules/lodash' => ['version' => '4.17.20']],
        ]));

        $manifest = $this->provider()->manifestFor(new StoreTarget(7, 'https://shop.test'));

        $this->assertNotNull($manifest);
        $this->assertCount(1, $manifest->packagesFor(Ecosystem::Composer));
        $this->assertSame('acme/orm', $manifest->packagesFor(Ecosystem::Composer)[0]->name);
        $this->assertCount(1, $manifest->packagesFor(Ecosystem::Npm));
        $this->assertSame('lodash', $manifest->packagesFor(Ecosystem::Npm)[0]->name);
    }

    public function test_returns_null_when_no_lockfiles_present(): void
    {
        $manifest = $this->provider()->manifestFor(new StoreTarget(7, 'https://shop.test'));
        $this->assertNull($manifest);
    }

    public function test_returns_manifest_with_only_composer_when_npm_absent(): void
    {
        file_put_contents($this->base.'/7/composer.lock', json_encode([
            'packages' => [['name' => 'acme/orm', 'version' => '1.2.0']],
        ]));

        $manifest = $this->provider()->manifestFor(new StoreTarget(7, 'https://shop.test'));

        $this->assertNotNull($manifest);
        $this->assertCount(1, $manifest->packagesFor(Ecosystem::Composer));
        $this->assertCount(0, $manifest->packagesFor(Ecosystem::Npm));
    }

    public function test_throws_when_a_present_lockfile_cannot_be_read(): void
    {
        if (! function_exists('posix_getuid') || posix_getuid() === 0) {
            $this->markTestSkipped('chmod-based unreadable-file test is unreliable as root.');
        }

        $path = $this->base.'/7/composer.lock';
        file_put_contents($path, '{"packages":[]}');
        chmod($path, 0000);

        try {
            $this->expectException(\RuntimeException::class);
            $this->provider()->manifestFor(new StoreTarget(7, 'https://shop.test'));
        } finally {
            chmod($path, 0644); // ensure tearDown can unlink it
        }
    }
}
