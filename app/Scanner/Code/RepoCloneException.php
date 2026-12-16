<?php

declare(strict_types=1);

namespace App\Scanner\Code;

use RuntimeException;

/** A repository could not be cloned. The message is always free of credentials. */
final class RepoCloneException extends RuntimeException
{
    /** Build an exception whose message has every form of the spec's credentials removed. */
    public static function scrubbed(string $message, RepoSpec $spec): self
    {
        return new self(self::scrub($message, $spec));
    }

    public static function scrub(string $message, RepoSpec $spec): string
    {
        if ($spec->token !== null && $spec->token !== '') {
            $header = GitCommandBuilder::authorizationHeader($spec);
            $basic = base64_encode($spec->username.':'.$spec->token);
            // Longest first so the full header is replaced as a unit.
            $message = str_replace([$header, $basic, $spec->token], '***', $message);
        }

        // Any URL userinfo (user:pass@) that git or a remote echoed back.
        return (string) preg_replace('#(\b[a-z][a-z0-9+.-]*://)[^/@\s\'"]+@#i', '$1***@', $message);
    }
}
