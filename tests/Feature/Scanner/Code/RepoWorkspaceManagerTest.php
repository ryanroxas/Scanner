<?php

declare(strict_types=1);

namespace Tests\Feature\Scanner\Code;

use App\Scanner\Code\GitRepoCloner;
use App\Scanner\Code\RepoCloneException;
use App\Scanner\Code\RepoCloner;
use App\Scanner\Code\RepoSpec;
use App\Scanner\Code\RepoWorkspace;
use App\Scanner\Code\RepoWorkspaceManager;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class RepoWorkspaceManagerTest extends TestCase
{
    private const TOKEN = 'ghp_SuperSecretToken123';

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/repo-ws-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function spec(?string $token = self::TOKEN, string $url = 'https://github.com/acme/app.git'): RepoSpec
    {
        return new RepoSpec($url, null, 'x-access-token', $token);
    }

    /** A cloner that writes $bytes of content into $dest, or throws. */
    private function fakeCloner(int $bytes = 10, ?\Throwable $throw = null): RepoCloner
    {
        return new class($bytes, $throw) implements RepoCloner
        {
            public ?string $dest = null;

            public function __construct(private int $bytes, private ?\Throwable $throw) {}

            public function clone(RepoSpec $spec, string $dest): void
            {
                $this->dest = $dest;
                mkdir($dest.'/src', 0777, true);
                file_put_contents($dest.'/src/app.php', str_repeat('a', $this->bytes));
                if ($this->throw) {
                    throw $this->throw;
                }
            }
        };
    }

    private function manager(RepoCloner $cloner, int $maxMb = 500, int $staleSeconds = 900): RepoWorkspaceManager
    {
        return new RepoWorkspaceManager($cloner, $this->base, $maxMb, $staleSeconds);
    }

    public function test_open_clones_into_scan_dir(): void
    {
        $cloner = $this->fakeCloner();

        $ws = $this->manager($cloner)->open($this->spec(), 42);

        $this->assertInstanceOf(RepoWorkspace::class, $ws);
        $this->assertSame($this->base.'/42', $ws->path);
        $this->assertSame($ws->path, $cloner->dest);
        $this->assertFileExists($ws->path.'/src/app.php');
    }

    public function test_open_replaces_leftover_dir_for_same_scan(): void
    {
        mkdir($this->base.'/42', 0777, true);
        file_put_contents($this->base.'/42/stale.txt', 'x');

        $ws = $this->manager($this->fakeCloner())->open($this->spec(), 42);

        $this->assertFileDoesNotExist($ws->path.'/stale.txt');
        $this->assertFileExists($ws->path.'/src/app.php');
    }

    public function test_close_deletes_workspace(): void
    {
        $manager = $this->manager($this->fakeCloner());
        $ws = $manager->open($this->spec(), 7);

        $manager->close($ws);

        $this->assertDirectoryDoesNotExist($ws->path);
    }

    public function test_close_never_throws(): void
    {
        $this->manager($this->fakeCloner())->close(new RepoWorkspace($this->base.'/does-not-exist'));

        $this->addToAssertionCount(1);
    }

    public function test_open_sweeps_stale_workspaces(): void
    {
        mkdir($this->base.'/1/sub', 0777, true);
        file_put_contents($this->base.'/1/sub/f.txt', 'x');
        touch($this->base.'/1', time() - 1000);
        mkdir($this->base.'/2', 0777, true); // fresh: another scan still running

        $this->manager($this->fakeCloner(), staleSeconds: 900)->open($this->spec(), 3);

        $this->assertDirectoryDoesNotExist($this->base.'/1');
        $this->assertDirectoryExists($this->base.'/2');
        $this->assertDirectoryExists($this->base.'/3');
    }

    public function test_oversized_repo_is_rejected_and_deleted(): void
    {
        try {
            $this->manager($this->fakeCloner(bytes: 1024), maxMb: 0)->open($this->spec(), 9);
            $this->fail('Expected RepoCloneException');
        } catch (RepoCloneException $e) {
            $this->assertStringContainsString('MB', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base.'/9');
    }

    public function test_clone_failure_deletes_dir_and_wraps_exception(): void
    {
        $cloner = $this->fakeCloner(throw: new RuntimeException('boom '.self::TOKEN));

        try {
            $this->manager($cloner)->open($this->spec(), 5);
            $this->fail('Expected RepoCloneException');
        } catch (RepoCloneException $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base.'/5');
    }

    public function test_clone_error_message_is_scrubbed(): void
    {
        config(['scanner.repo.git_binary' => base_path('tests/fixtures/fake-git.sh')]);
        $cloner = $this->app->make(RepoCloner::class);
        $this->assertInstanceOf(GitRepoCloner::class, $cloner);

        try {
            $cloner->clone($this->spec(), $this->base.'/1');
            $this->fail('Expected RepoCloneException');
        } catch (RepoCloneException $e) {
            $message = $e->getMessage();
            $b64 = base64_encode('x-access-token:'.self::TOKEN);
            $this->assertStringContainsString('fatal: unable to access', $message); // stderr surfaced
            $this->assertStringContainsString('github.com/acme/app.git', $message); // URL kept (no secret in it)
            $this->assertStringNotContainsString(self::TOKEN, $message);
            $this->assertStringNotContainsString($b64, $message);
            $this->assertStringNotContainsString('Basic '.$b64, $message);
            $this->assertStringContainsString('***', $message);
        }
    }

    public function test_clone_error_scrubs_url_userinfo(): void
    {
        config(['scanner.repo.git_binary' => base_path('tests/fixtures/fake-git.sh')]);

        try {
            $this->app->make(RepoCloner::class)
                ->clone($this->spec(token: null, url: 'https://someone:hunter2@github.com/x.git'), $this->base.'/1');
            $this->fail('Expected RepoCloneException');
        } catch (RepoCloneException $e) {
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
            $this->assertStringContainsString('https://***@github.com/x.git', $e->getMessage());
        }
    }

    public function test_workspace_memo_runs_callable_once_per_key(): void
    {
        $ws = new RepoWorkspace('/tmp/x');
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;

            return ['result'];
        };

        $this->assertSame(['result'], $ws->memo('trivy', $fn));
        $this->assertSame(['result'], $ws->memo('trivy', $fn));
        $this->assertSame(1, $calls);
        $this->assertSame('other', $ws->memo('k2', fn () => 'other'));
    }

    public function test_manager_resolves_from_container_with_config(): void
    {
        config(['scanner.repo.workspace_path' => $this->base]);
        $this->app->instance(RepoCloner::class, $this->fakeCloner());

        $ws = $this->app->make(RepoWorkspaceManager::class)->open($this->spec(), 11);

        $this->assertSame($this->base.'/11', $ws->path);
    }
}
