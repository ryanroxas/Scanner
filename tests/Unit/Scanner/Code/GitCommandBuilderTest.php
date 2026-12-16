<?php

declare(strict_types=1);

namespace Tests\Unit\Scanner\Code;

use App\Scanner\Code\GitCommandBuilder;
use App\Scanner\Code\RepoSpec;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GitCommandBuilderTest extends TestCase
{
    private const URL = 'https://github.com/acme/app.git';

    private const TOKEN = 'ghp_SuperSecretToken123';

    private function spec(?string $token = self::TOKEN, ?string $branch = null, string $username = 'x-access-token'): RepoSpec
    {
        return new RepoSpec(self::URL, $branch, $username, $token);
    }

    public function test_token_never_in_argv(): void
    {
        $cmd = (new GitCommandBuilder)->build($this->spec(), '/tmp/ws/1');
        $joined = implode(' ', $cmd['argv']);

        $this->assertStringNotContainsString(self::TOKEN, $joined);
        $this->assertStringNotContainsString(base64_encode('x-access-token:'.self::TOKEN), $joined);
    }

    public function test_token_sent_as_basic_auth_header_via_env(): void
    {
        $env = (new GitCommandBuilder)->build($this->spec(username: 'deploy'), '/tmp/ws/1')['env'];

        $this->assertSame('1', $env['GIT_CONFIG_COUNT']);
        $this->assertSame('http.https://github.com/.extraHeader', $env['GIT_CONFIG_KEY_0']);
        $this->assertStringStartsWith('Authorization: Basic ', $env['GIT_CONFIG_VALUE_0']);
        $encoded = substr($env['GIT_CONFIG_VALUE_0'], strlen('Authorization: Basic '));
        $this->assertSame('deploy:'.self::TOKEN, base64_decode($encoded, true));
        $this->assertSame('0', $env['GIT_TERMINAL_PROMPT']);
        $this->assertSame('/bin/true', $env['GIT_ASKPASS']);
    }

    public function test_no_auth_env_without_token(): void
    {
        $env = (new GitCommandBuilder)->build($this->spec(token: null), '/tmp/ws/1')['env'];

        $this->assertSame([
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_ASKPASS' => '/bin/true',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_LFS_SKIP_SMUDGE' => '1',
        ], $env);
    }

    public function test_git_is_isolated_from_global_and_system_config_with_token(): void
    {
        $env = (new GitCommandBuilder)->build($this->spec(), '/d')['env'];

        $this->assertSame('1', $env['GIT_CONFIG_NOSYSTEM']);
        $this->assertSame('/dev/null', $env['GIT_CONFIG_GLOBAL']);
        $this->assertSame('1', $env['GIT_LFS_SKIP_SMUDGE']);
    }

    public function test_auth_header_is_scoped_to_the_repo_origin(): void
    {
        $spec = new RepoSpec('https://Git.Example.com:8443/team/app.git', null, 'x-access-token', self::TOKEN);

        $env = (new GitCommandBuilder)->build($spec, '/d')['env'];

        $this->assertSame('http.https://git.example.com:8443/.extraHeader', $env['GIT_CONFIG_KEY_0']);
    }

    public function test_unparseable_url_with_token_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new GitCommandBuilder)->build(new RepoSpec('not a url', null, 'x-access-token', self::TOKEN), '/d');
    }

    public function test_branch_flag_only_when_set(): void
    {
        $builder = new GitCommandBuilder;

        $this->assertNotContains('--branch', $builder->build($this->spec(), '/d')['argv']);

        $argv = $builder->build($this->spec(branch: 'release/1.2'), '/d')['argv'];
        $i = array_search('--branch', $argv, true);
        $this->assertNotFalse($i);
        $this->assertSame('release/1.2', $argv[$i + 1]);
        $this->assertLessThan(array_search('--', $argv, true), $i);
    }

    public function test_url_follows_double_dash(): void
    {
        $argv = (new GitCommandBuilder)->build($this->spec(branch: 'main'), '/tmp/ws/7')['argv'];

        $this->assertSame([
            'git', '-c', 'protocol.allow=never', '-c', 'protocol.https.allow=always',
            '-c', 'core.hooksPath=/dev/null', 'clone', '--depth=1', '--single-branch',
            '--no-tags', '--no-recurse-submodules', '--branch', 'main', '--', self::URL, '/tmp/ws/7',
        ], $argv);
    }

    public function test_git_binary_is_configurable(): void
    {
        $argv = (new GitCommandBuilder('/usr/local/bin/git'))->build($this->spec(), '/d')['argv'];

        $this->assertSame('/usr/local/bin/git', $argv[0]);
    }

    /** @return array<string, array{string, ?string}> */
    public static function controlCharCredentials(): array
    {
        return [
            'CRLF in token' => ['x-access-token', "tok\r\nX-Injected: 1"],
            'LF in token' => ['x-access-token', "tok\nevil"],
            'NUL in token' => ['x-access-token', "tok\0"],
            'DEL in token' => ['x-access-token', "tok\x7F"],
            'CRLF in username' => ["user\r\nX-Injected: 1", 'tok'],
            'tab in username' => ["us\ter", 'tok'],
        ];
    }

    #[DataProvider('controlCharCredentials')]
    public function test_control_characters_in_credentials_are_rejected(string $username, string $token): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new GitCommandBuilder)->build($this->spec(token: $token, username: $username), '/d');
    }

    public function test_branch_starting_with_dash_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new GitCommandBuilder)->build($this->spec(branch: '--upload-pack=evil'), '/d');
    }
}
