<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Twig\Loader\FilesystemLoader;

/**
 * Templates from the disk, compiled again whenever the file on the disk was
 * replaced. A file from a package keeps the date it has in the package, which
 * can be older than the compiled copy of the version before: going by that
 * date alone, an update would go on showing the old template. The time the
 * file was put there (ctime) cannot be set, so it tells.
 */
final class TemplateLoader extends FilesystemLoader
{
    public function isFresh(string $name, int $time): bool
    {
        $path = $this->findTemplate($name);

        return $path === null || max((int) filemtime($path), (int) filectime($path)) < $time;
    }
}
