<?php

declare(strict_types=1);

namespace Modulento\Core\Account;

/**
 * A readable name for the browser of a remembered login, "Firefox · Windows",
 * from what the browser says about itself. Only for showing: that text can
 * claim anything, so nothing may be decided by it.
 */
final class DeviceName
{
    /** The first match counts: Edge and Opera also call themselves Chrome, and Chrome Safari. */
    private const BROWSERS = [
        'Edg' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox/' => 'Firefox', 'FxiOS' => 'Firefox',
        'CriOS' => 'Chrome', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari',
    ];
    private const SYSTEMS = [
        'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'macOS', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux',
    ];
    private const MAX_LENGTH = 80;

    public static function of(string $userAgent): string
    {
        $parts = array_filter([self::find(self::BROWSERS, $userAgent), self::find(self::SYSTEMS, $userAgent)]);

        return $parts !== [] ? implode(' · ', $parts) : mb_strimwidth($userAgent, 0, self::MAX_LENGTH, '…');
    }

    /** @param array<string, string> $names */
    private static function find(array $names, string $userAgent): ?string
    {
        foreach ($names as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                return $name;
            }
        }

        return null;
    }
}
