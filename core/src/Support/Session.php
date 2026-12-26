<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\Site\Site;

final class Session
{
    // A generic name instead of "PHPSESSID", which tells tech-detection
    // tools the stack at a glance.
    private const COOKIE_NAME = 'sid';
    private const SITE = '_site';

    /**
     * @param string $site the site the session belongs to. All sites keep
     *        their sessions in one place, so an id from one of them could
     *        be sent to another; there it starts empty instead.
     */
    public static function start(string $site = Site::MAIN): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        // Never adopts a session id the server did not hand out itself.
        ini_set('session.use_strict_mode', '1');
        session_name(self::COOKIE_NAME);
        session_set_cookie_params([
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        if ($_SESSION !== [] && ($_SESSION[self::SITE] ?? Site::MAIN) !== $site) {
            session_abort();
            session_id((string) session_create_id());
            session_start();
        }
        // Left out for the main site: its sessions stay as they always were.
        if ($site !== Site::MAIN) {
            $_SESSION[self::SITE] = $site;
        }
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public static function flash(string $key, string $message): void
    {
        $_SESSION['_flash'][$key] = $message;
    }

    /** @return array<string, string> */
    public static function pullFlashes(): array
    {
        $flashes = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $flashes;
    }

    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(self::COOKIE_NAME, '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
        }
        session_destroy();
    }
}
