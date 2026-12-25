<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\Account\Tokens;

/**
 * Lets an app that is logged in with its token open a page of this site in
 * an embedded browser, logged in as the same account: the app asks for a
 * code and opens /webview/session?code=... with it, which starts an
 * ordinary session.
 *
 * The code is an ordinary one-time token (see Account\Tokens): only its
 * hash is stored, it works once, and a new one replaces the last. It is
 * valid for a minute, long enough to open one page and short enough to be
 * worth nothing when it shows up in a log. Nothing but this database can
 * make one - not even the installation's key file.
 */
final class WebviewHandoff
{
    public const TTL_SECONDS = 60;

    public function __construct(private Tokens $tokens)
    {
    }

    /** @param string|null $path a path of this site to open afterwards; anything else is left out */
    public function issue(int $accountId, ?string $path = null, int $ttlSeconds = self::TTL_SECONDS): string
    {
        $path = self::localPath($path);

        // The column holds 255 characters; a longer path is left out.
        return $this->tokens->create($accountId, Tokens::WEBVIEW, $ttlSeconds, $path !== null && strlen($path) <= 255 ? $path : null);
    }

    /** @return array{account_id: int, path: ?string}|null null for a code that was used, has expired or is none */
    public function redeem(mixed $code): ?array
    {
        $data = is_string($code) && preg_match('/\A[a-f0-9]{64}\z/', $code) === 1 ? $this->tokens->consume($code, Tokens::WEBVIEW) : null;

        return $data !== null ? ['account_id' => $data['account_id'], 'path' => self::localPath($data['payload'])] : null;
    }

    /** A path of this site, or null: never a full or protocol-relative address. */
    public static function localPath(mixed $path): ?string
    {
        if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//')
            || str_contains($path, '\\') || preg_match('/[\x00-\x20]/', $path) === 1) {
            return null;
        }

        return $path;
    }
}
