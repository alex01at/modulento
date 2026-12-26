<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

/**
 * Which domain belongs to which site: var/sites/sites.json. A file rather
 * than a table, because the domain decides which database is opened.
 *
 * Without the file there is one site, it answers on every domain, and
 * nothing differs from an installation that never heard of this. With it,
 * an unknown domain gets no site at all - never the main one instead.
 */
final class Sites
{
    public const FILE = 'var/sites/sites.json';
    private const ID_PATTERN = '/^(?!main$)[a-z][a-z0-9-]{1,31}$/D';
    private const DOMAIN_PATTERN = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    private string $root;
    /** @var array{main: array{domains: string[]}, sites: array<string, array<string, mixed>>}|null */
    private ?array $data = null;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    /** Whether this installation serves more than one site. */
    public function active(): bool
    {
        return file_exists($this->path());
    }

    /** The site a request's Host header names, or null for a domain nobody set up. */
    public function resolve(string $host): ?Site
    {
        if (!$this->active()) {
            return Site::main($this->root);
        }

        $domain = self::normalize($host);
        if ($domain === '') {
            return null;
        }
        foreach ($this->all() as $site) {
            if (in_array($domain, $site->domains, true)) {
                return $site;
            }
        }

        return null;
    }

    /** @return array<string, Site> by id, the main site first */
    public function all(): array
    {
        $data = $this->data();
        $sites = [Site::MAIN => new Site(Site::MAIN, $this->root, $data['main']['domains'])];
        foreach ($data['sites'] as $id => $site) {
            $sites[$id] = new Site($id, $this->root, $site['domains'], $site['locked'], $site['extensions'], $site['themes']);
        }

        return $sites;
    }

    /** @return array<string, Site> every site but the main one */
    public function others(): array
    {
        return array_diff_key($this->all(), [Site::MAIN => true]);
    }

    public function find(string $id): ?Site
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * Replaces what is recorded about a site, or adds it.
     *
     * @throws SiteException
     */
    public function save(Site $site): void
    {
        $this->change(static fn (array $data): array => self::with($data, $site));
    }

    /**
     * Adds a site and, if it is the first one, records the main site's own
     * domains with it - in one step: the file alone already means that
     * unknown domains are turned away.
     *
     * @param string[] $mainDomains
     * @param bool $try only find out whether it would work
     * @throws SiteException
     */
    public function add(Site $site, array $mainDomains, bool $try = false): void
    {
        $add = function (array $data) use ($site, $mainDomains): array {
            if ($site->isMain() || isset($data['sites'][$site->id])) {
                throw new SiteException('core.site.error.id');
            }
            if ($data['main']['domains'] === []) {
                $data = self::with($data, new Site(Site::MAIN, $this->root, $mainDomains));
            }

            return self::with($data, $site);
        };

        $try ? $add($this->read()) : $this->change($add);
    }

    /**
     * @param array{main: array{domains: string[]}, sites: array<string, array<string, mixed>>} $data
     * @return array{main: array{domains: string[]}, sites: array<string, array<string, mixed>>}
     */
    private static function with(array $data, Site $site): array
    {
        if (!$site->isMain() && preg_match(self::ID_PATTERN, $site->id) !== 1) {
            throw new SiteException('core.site.error.id');
        }

        $domains = self::cleanDomains($site->domains);
        foreach (['main' => $data['main']] + $data['sites'] as $id => $other) {
            $taken = $id !== $site->id ? array_intersect($domains, $other['domains']) : [];
            if ($taken !== []) {
                throw new SiteException('core.site.error.domain_taken', ['domain' => reset($taken)]);
            }
        }

        if ($site->isMain()) {
            $data['main']['domains'] = $domains;

            return $data;
        }
        // Without its own domains on record the main site could no longer be
        // reached the moment this file exists.
        if ($data['main']['domains'] === []) {
            throw new SiteException('core.site.error.main_domain');
        }
        $data['sites'][$site->id] = [
            'domains' => $domains,
            'locked' => $site->locked,
            'extensions' => array_values(array_unique($site->extensions)),
            'themes' => array_values(array_unique($site->themes)),
        ];

        return $data;
    }

    /**
     * Takes a site off the list. Its folder and database stay, see
     * SiteProvisioner::delete(). With the last one the list itself goes:
     * the installation is one with a single domain again.
     */
    public function remove(string $id): void
    {
        $this->change(static function (array $data) use ($id): array {
            unset($data['sites'][$id]);

            return $data;
        });
    }

    /** A host name as it is stored and compared: lower case, without port or final dot, "" when it is none. */
    public static function normalize(string $host): string
    {
        $host = rtrim((string) preg_replace('/:\d+$/', '', mb_strtolower(trim($host))), '.');
        if (preg_match('/[^\x00-\x7f]/', $host) === 1) {
            $host = function_exists('idn_to_ascii') ? (string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : '';
        }

        return preg_match(self::DOMAIN_PATTERN, $host) === 1 ? $host : '';
    }

    /**
     * @param string[] $domains
     * @return string[]
     */
    private static function cleanDomains(array $domains): array
    {
        $clean = [];
        foreach ($domains as $domain) {
            $name = self::normalize($domain);
            if ($name === '') {
                throw new SiteException('core.site.error.domain', ['domain' => $domain]);
            }
            $clean[] = $name;
        }
        if ($clean === []) {
            throw new SiteException('core.site.error.domain', ['domain' => '']);
        }

        return array_values(array_unique($clean));
    }

    private function path(): string
    {
        return $this->root . '/' . self::FILE;
    }

    /** @return array{main: array{domains: string[]}, sites: array<string, array<string, mixed>>} */
    private function data(): array
    {
        return $this->data ??= $this->read();
    }

    /** @return array{main: array{domains: string[]}, sites: array<string, array<string, mixed>>} */
    private function read(): array
    {
        if (!$this->active()) {
            return ['main' => ['domains' => []], 'sites' => []];
        }

        // Anything unexpected stops here: guessing could show one site's
        // data on another one's domain.
        $data = json_decode((string) @file_get_contents($this->path()), true);
        $valid = is_array($data) && self::isStrings($data['main']['domains'] ?? null) && is_array($data['sites'] ?? null);
        foreach ($valid ? $data['sites'] : [] as $id => $site) {
            $valid = $valid && preg_match(self::ID_PATTERN, (string) $id) === 1 && is_array($site)
                && self::isStrings($site['domains'] ?? null) && is_bool($site['locked'] ?? null)
                && self::isStrings($site['extensions'] ?? null) && self::isStrings($site['themes'] ?? null);
        }
        if (!$valid) {
            throw new SiteException('core.site.error.file', ['path' => self::FILE]);
        }

        return $data;
    }

    private static function isStrings(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value;
    }

    /** @param callable(array): array $change */
    private function change(callable $change): void
    {
        $dir = dirname($this->path());
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
        }

        $lock = @fopen($dir . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
        }

        try {
            $data = $change($this->read());
            if ($data['sites'] === []) {
                if ($this->active() && !@unlink($this->path())) {
                    throw new SiteException('core.site.error.not_writable', ['path' => self::FILE]);
                }
                $this->data = null;

                return;
            }
            $json = json_encode(
                ['main' => $data['main'], 'sites' => (object) $data['sites']],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
            // Written aside and renamed: a request never reads half a file.
            $tmp = $this->path() . '.' . bin2hex(random_bytes(6));
            if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $this->path())) {
                @unlink($tmp);
                throw new SiteException('core.site.error.not_writable', ['path' => self::FILE]);
            }
            $this->data = null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
