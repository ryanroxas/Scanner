<?php

declare(strict_types=1);

namespace App\Scanner\Code;

use InvalidArgumentException;

/**
 * Builds the argv + environment for a hardened, shallow `git clone`.
 *
 * The access token is only ever passed through the environment, as an
 * `http.extraHeader` injected via GIT_CONFIG_* — never in argv, the URL or
 * the clone's .git/config.
 */
final class GitCommandBuilder
{
    private const CONTROL_CHARS = '/[\x00-\x1F\x7F]/';

    public function __construct(private readonly string $gitBinary = 'git') {}

    /** @return array{argv: list<string>, env: array<string, string>} */
    public function build(RepoSpec $spec, string $dest): array
    {
        if (preg_match(self::CONTROL_CHARS, $spec->username) === 1
            || ($spec->token !== null && preg_match(self::CONTROL_CHARS, $spec->token) === 1)) {
            throw new InvalidArgumentException('Repository credentials must not contain control characters.');
        }

        if ($spec->branch !== null && str_starts_with($spec->branch, '-')) {
            throw new InvalidArgumentException('Repository branch must not start with "-".');
        }

        $argv = [
            $this->gitBinary,
            '-c', 'protocol.allow=never',
            '-c', 'protocol.https.allow=always',
            '-c', 'core.hooksPath=/dev/null',
            'clone', '--depth=1', '--single-branch', '--no-tags', '--no-recurse-submodules',
        ];

        if ($spec->branch !== null && $spec->branch !== '') {
            array_push($argv, '--branch', $spec->branch);
        }

        array_push($argv, '--', $spec->url, $dest);

        // Isolate git from the worker's system/global config (credential helpers,
        // url.*.insteadOf, a global git-lfs filter) and never run LFS smudge,
        // which could fetch from a repo-chosen lfs.url before the size guard.
        $env = [
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_ASKPASS' => '/bin/true',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_LFS_SKIP_SMUDGE' => '1',
        ];

        if ($spec->token !== null && $spec->token !== '') {
            $env['GIT_CONFIG_COUNT'] = '1';
            // URL-scoped so the header is only ever sent to the repo's own origin.
            $env['GIT_CONFIG_KEY_0'] = 'http.'.self::origin($spec->url).'.extraHeader';
            $env['GIT_CONFIG_VALUE_0'] = self::authorizationHeader($spec);
        }

        return ['argv' => $argv, 'env' => $env];
    }

    /** `scheme://host[:port]/` of the repo URL, lower-cased, for http.<url>.* config scoping. */
    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || preg_match('/[^a-z0-9.\-\[\]:]/', $host) === 1) {
            throw new InvalidArgumentException('Repository URL has no usable scheme and host.');
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '').'/';
    }

    /** The full `Authorization: Basic …` header value for a spec with a token. */
    public static function authorizationHeader(RepoSpec $spec): string
    {
        return 'Authorization: Basic '.base64_encode($spec->username.':'.$spec->token);
    }
}
