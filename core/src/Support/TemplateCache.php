<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\Site\Sites;

/**
 * The compiled templates in <data>/cache/twig, of every site of the
 * installation. They come back by themselves with the next page.
 */
final class TemplateCache
{
    /** @return bool false if something could not be deleted */
    public static function clear(Sites $sites): bool
    {
        $done = true;
        foreach ($sites->all() as $site) {
            $dir = $site->dataDir() . '/cache/twig';
            $done = (!is_dir($dir) || self::emptyDir($dir)) && $done;
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return $done;
    }

    /** A link is removed itself, never followed. */
    private static function emptyDir(string $dir): bool
    {
        $done = true;
        foreach (@scandir($dir) ?: [] as $name) {
            $path = $dir . '/' . $name;
            if ($name === '.' || $name === '..' || $name === '.gitignore' || $name === '.gitkeep') {
                continue;
            }
            if (is_dir($path) && !is_link($path)) {
                self::emptyDir($path);
                @rmdir($path);
            } else {
                @unlink($path);
            }
            clearstatcache(true, $path);
            $done = !file_exists($path) && !is_link($path) && $done;
        }

        return $done;
    }
}
