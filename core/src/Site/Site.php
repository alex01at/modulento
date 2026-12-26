<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

/**
 * One website this installation serves. The code, extensions/ and themes/
 * are shared by all of them; everything else - .env, database, uploads,
 * texts, logs, backups - belongs to one site and lies in its data folder.
 *
 * The main site keeps the places it always had (.env, var/, lang/), so an
 * installation with a single domain never notices any of this.
 */
final class Site
{
    public const MAIN = 'main';

    /**
     * What changes code every site runs, or belongs to whoever runs the
     * installation. An administrator of another site holds every right in
     * a database of their own, so roles cannot keep them out - this does.
     */
    private const MAIN_ONLY = '#^/admin/(?:packages/(?:install|upload)|packages/[^/]+/[^/]+/(?:update|remove)|(?:licenses|shop|support|updates)(?:/.*)?)$#';

    /**
     * @param string[] $domains
     * @param string[] $extensions the extensions this site may switch on (the main site: all)
     * @param string[] $themes the themes it may use besides "default" (the main site: all)
     */
    public function __construct(
        public readonly string $id,
        public readonly string $root,
        public readonly array $domains = [],
        public readonly bool $locked = false,
        public readonly array $extensions = [],
        public readonly array $themes = []
    ) {
    }

    public static function main(string $root): self
    {
        return new self(self::MAIN, rtrim($root, '/'));
    }

    public function isMain(): bool
    {
        return $this->id === self::MAIN;
    }

    public function dataDir(): string
    {
        return $this->root . '/var' . ($this->isMain() ? '' : '/sites/' . $this->id);
    }

    public function envFile(): string
    {
        return ($this->isMain() ? $this->root : $this->dataDir()) . '/.env';
    }

    /** The site's own wording of texts, see Translator::loadOverrides(). */
    public function langDir(): string
    {
        return ($this->isMain() ? $this->root : $this->dataDir()) . '/lang';
    }

    /** @return string[]|null null: no limit */
    public function allowedExtensions(): ?array
    {
        return $this->isMain() ? null : $this->extensions;
    }

    /** @return string[]|null null: no limit */
    public function allowedThemes(): ?array
    {
        return $this->isMain() ? null : ['default', ...$this->themes];
    }

    public function forbids(string $path): bool
    {
        return !$this->isMain() && preg_match(self::MAIN_ONLY, $path) === 1;
    }
}
