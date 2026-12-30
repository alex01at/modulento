<?php

declare(strict_types=1);

namespace Modulento\Core\Package;

use Modulento\Core\App;
use Modulento\Core\Support\Clock;
use Modulento\Core\Support\PackageSignature;
use Modulento\Core\Support\ReleaseClient;
use Modulento\Core\Support\ReleaseSource;
use Modulento\Core\Support\SafeArchive;
use Modulento\Core\Support\UpdateException;
use PDO;

/**
 * Installs and updates extensions and themes from the releases of their
 * own GitHub repositories. A package is a release whose zip contains the
 * extension's or theme's folder content (extension.json or theme.json at
 * the top) together with a ".sha256" file - and, for official packages and
 * everything from the license server, the publisher's ".sig" file
 * (Support\PackageSignature).
 *
 * Installing a package means running someone else's code on this server.
 * Only repositories matching PACKAGE_SOURCES can be installed from, a
 * package keeps the repository it first came from, and what the core
 * ships itself cannot be replaced by a package.
 */
final class Packages
{
    public const KINDS = ['extension', 'theme'];

    /** Shipped with the core: a core update would overwrite a package of the same name again. */
    private const SHIPPED = ['extension' => ['example'], 'theme' => ['default', 'admin']];

    /**
     * What the project maintains in repositories of its own, so that a
     * fresh installation finds it without knowing the names. The owner
     * is the one of UPDATE_REPO; "key" is a one-line description.
     */
    public const OFFICIAL = [
        ['kind' => 'extension', 'id' => 'freelancer', 'name' => 'modulento-ext-freelancer', 'key' => 'core.package.official.freelancer'],
        ['kind' => 'extension', 'id' => 'auction', 'name' => 'modulento-ext-auction', 'key' => 'core.package.official.auction'],
        ['kind' => 'extension', 'id' => 'blog', 'name' => 'modulento-ext-blog', 'key' => 'core.package.official.blog'],
        ['kind' => 'theme', 'id' => 'indigo', 'name' => 'modulento-theme-indigo', 'key' => 'core.package.official.indigo'],
    ];

    /**
     * @param string[] $allowedSources patterns like "owner/*" or "owner/name"
     * @param bool $mainSite false on any other site of the installation: every site runs
     *        the code in extensions/ and themes/, so only the main one may change it
     */
    public function __construct(
        private PDO $db,
        private ReleaseSource $releases,
        private string $extensionsDir,
        private string $themesDir,
        private string $workDir,
        private array $allowedSources,
        private PackageSignature $signatures,
        private string $coreVersion = '0.0.0',
        private bool $mainSite = true
    ) {
    }

    /** @return string[] */
    public function allowedSources(): array
    {
        return $this->allowedSources;
    }

    public function isAllowed(string $repo): bool
    {
        // A licensed product is gated by its license server, not by this
        // list - the owner-pattern allowlist below is about which GitHub
        // repositories are trusted to run as code on this server at all;
        // for a license: repo, only a key the operator actually entered
        // (License\LicenseKeys) ever gets a release, which is a stronger
        // gate than an owner pattern could add.
        if (self::isLicensedRepo($repo)) {
            return true;
        }
        if (!ReleaseClient::isRepository($repo)) {
            return false;
        }

        foreach ($this->allowedSources as $pattern) {
            if (fnmatch($pattern, $repo, FNM_CASEFOLD)) {
                return true;
            }
        }

        return false;
    }

    /** Whether $repo names a product sold under its own license rather than a GitHub repository. */
    public static function isLicensedRepo(string $repo): bool
    {
        return preg_match('/^license:[a-z][a-z0-9_-]{0,63}$/', $repo) === 1;
    }

    /** Whether a name belongs to what the core itself brings along. */
    public static function isShipped(string $kind, string $id): bool
    {
        return in_array($id, self::SHIPPED[$kind] ?? [], true);
    }

    /** @return array<int, array{kind: string, id: string, repo: string, version: string, installed_at: string}> */
    public function installed(): array
    {
        return $this->db->query('SELECT * FROM package ORDER BY kind, id')->fetchAll();
    }

    public function find(string $kind, string $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM package WHERE kind = :kind AND id = :id');
        $stmt->execute(['kind' => $kind, 'id' => $id]);

        return $stmt->fetch() ?: null;
    }

    /** The newest released version of a repository. @throws UpdateException */
    public function latestVersion(string $repo): string
    {
        return $this->releases->latest($repo)['version'];
    }

    /** The source of packages uploaded as a zip: not a repository, so they are not updated from one. */
    public const UPLOAD_SOURCE = 'upload';
    public const MAX_UPLOAD_BYTES = 50 * 1024 * 1024;

    /** The repository a typed name or a GitHub address points to: "owner/name". */
    public static function repoFromInput(string $input): string
    {
        $input = trim($input);
        if (preg_match('#^(?:https?://)?(?:www\.)?github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?(?:/.*)?$#i', $input, $match) === 1) {
            return $match[1] . '/' . $match[2];
        }

        return $input;
    }

    /**
     * Installs a package from a zip file the administrator uploaded. The
     * checksum is that of the uploaded file itself.
     *
     * @return array{kind: string, id: string, version: string, updated: bool}
     * @throws UpdateException
     */
    public function installUpload(string $uploaded): array
    {
        $this->requireMainSite();
        $this->ensureDir($this->workDir . '/staging');
        $zipPath = $this->workDir . '/staging/upload-' . bin2hex(random_bytes(6)) . '.zip';
        if (!@copy($uploaded, $zipPath)) {
            throw new UpdateException('core.package.error.upload');
        }

        return $this->installArchive($zipPath, (string) hash_file('sha256', $zipPath), self::UPLOAD_SOURCE, self::manifestOf($zipPath)['version']);
    }

    /**
     * What the manifest inside a zip says, which must be a package at all.
     *
     * @return array{package: string, version: string} package: "extension:<id>" or "theme:<id>"
     * @throws UpdateException
     */
    private static function manifestOf(string $zipPath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new UpdateException('core.package.error.upload');
        }
        foreach (['extension', 'theme'] as $kind) {
            $json = $zip->getFromName($kind . '.json');
            if ($json === false) {
                continue;
            }
            $zip->close();
            $manifest = json_decode($json, true);
            if (!is_array($manifest) || !is_string($manifest['version'] ?? null)) {
                throw new UpdateException('core.package.error.manifest');
            }

            return [
                'package' => $kind . ':' . (is_string($manifest['id'] ?? null) ? $manifest['id'] : ''),
                'version' => $manifest['version'],
            ];
        }
        $zip->close();

        throw new UpdateException('core.package.error.manifest');
    }

    /**
     * Downloads the newest release of a repository and installs it, or
     * updates the package it already is.
     *
     * @return array{kind: string, id: string, version: string, updated: bool}
     * @throws UpdateException
     */
    public function install(string $repo): array
    {
        $this->requireMainSite();
        if (!$this->isAllowed($repo)) {
            throw new UpdateException('core.package.error.source', ['repo' => $repo]);
        }

        $release = $this->releases->latest($repo);

        // The one zip of the release that comes with a checksum.
        $zipName = null;
        foreach (array_keys($release['assets']) as $name) {
            if (str_ends_with($name, '.zip') && isset($release['assets'][$name . '.sha256'])) {
                $zipName = $name;
                break;
            }
        }
        if ($zipName === null) {
            throw new UpdateException('core.update.error.assets_missing', ['version' => $release['version']]);
        }

        $this->ensureDir($this->workDir . '/staging');
        $zipPath = $this->workDir . '/staging/package-' . bin2hex(random_bytes(6)) . '.zip';

        $signature = null;
        if (PackageSignature::isRequiredFor($repo)) {
            if (!isset($release['assets'][$zipName . '.sig'])) {
                throw new UpdateException('core.update.error.signature_missing', ['version' => $release['version']]);
            }
            $signature = $this->releases->signature($release['assets'][$zipName . '.sig']);
        }
        $sha256 = $this->releases->checksum($release['assets'][$zipName . '.sha256']);
        $this->releases->download($release['assets'][$zipName], $zipPath);

        return $this->installArchive($zipPath, $sha256, $repo, $release['version'], $signature);
    }

    /**
     * Verifies and installs an already downloaded package. One from an
     * official source needs its signature, see PackageSignature.
     *
     * @return array{kind: string, id: string, version: string, updated: bool}
     * @throws UpdateException
     */
    public function installArchive(string $zipPath, string $sha256, string $repo, string $version, ?string $signature = null): array
    {
        $this->requireMainSite();
        $actual = hash_file('sha256', $zipPath);
        if ($actual === false || !hash_equals(strtolower($sha256), $actual)) {
            @unlink($zipPath);
            throw new UpdateException('core.update.error.checksum');
        }
        if (PackageSignature::isRequiredFor($repo)) {
            try {
                $this->signatures->verify($signature, self::manifestOf($zipPath)['package'], $version, $actual);
            } catch (UpdateException $e) {
                @unlink($zipPath);
                throw $e;
            }
        }

        $extractDir = $this->workDir . '/extract/package-' . bin2hex(random_bytes(6));

        try {
            SafeArchive::extract($zipPath, $extractDir);
            [$kind, $id] = $this->inspect($extractDir, $version);

            $existing = $this->find($kind, $id);
            // A name that is taken stays with the repository it came from. Only
            // an uploaded package may move to an official source, whose
            // signature was checked above: from then on it gets updates.
            $adopts = $existing !== null && $existing['repo'] === self::UPLOAD_SOURCE && PackageSignature::isRequiredFor($repo);
            if ($existing !== null && !$adopts && strcasecmp($existing['repo'], $repo) !== 0) {
                throw new UpdateException('core.package.error.other_source', ['id' => $id, 'repo' => $existing['repo']]);
            }

            // Never quietly back to a version whose holes are known. Someone
            // who really wants an older one uploads its zip.
            if ($existing !== null && $repo !== self::UPLOAD_SOURCE && version_compare($version, $existing['version'], '<')) {
                throw new UpdateException('core.package.error.older', ['id' => $id, 'version' => $version, 'installed' => $existing['version']]);
            }

            $this->swap($extractDir, ($kind === 'extension' ? $this->extensionsDir : $this->themesDir) . '/' . $id, $kind . '-' . $id);
        } finally {
            @unlink($zipPath);
            SafeArchive::removeDir($extractDir);
        }

        $delete = $this->db->prepare('DELETE FROM package WHERE kind = :kind AND id = :id');
        $delete->execute(['kind' => $kind, 'id' => $id]);
        $insert = $this->db->prepare('INSERT INTO package (kind, id, repo, version, installed_at) VALUES (:kind, :id, :repo, :version, :now)');
        $insert->execute(['kind' => $kind, 'id' => $id, 'repo' => $repo, 'version' => $version, 'now' => Clock::now()]);

        if ($kind === 'extension') {
            // Otherwise the row would keep the version the extension had
            // when it was enabled. No row yet means never enabled.
            $this->db->prepare('UPDATE extension SET version = :version WHERE id = :id')->execute(['version' => $version, 'id' => $id]);
        }

        return ['kind' => $kind, 'id' => $id, 'version' => $version, 'updated' => $existing !== null];
    }

    /**
     * Uninstalls a package: its folder moves to backups/packages in the work folder, whether it
     * was installed here or copied onto the server by hand. The tables and
     * settings of an extension stay, so installing it again brings
     * everything back.
     */
    public function remove(string $kind, string $id): void
    {
        $this->requireMainSite();
        // The id becomes a folder name below.
        if (!in_array($kind, self::KINDS, true) || preg_match('/^[a-z][a-z0-9_]{1,31}$/', $id) !== 1) {
            throw new UpdateException('core.package.error.unknown');
        }
        if (self::isShipped($kind, $id)) {
            throw new UpdateException('core.package.error.shipped_remove', ['id' => $id]);
        }

        $dir = ($kind === 'extension' ? $this->extensionsDir : $this->themesDir) . '/' . $id;
        $there = is_link($dir) || is_dir($dir);
        if (!$there && $this->find($kind, $id) === null) {
            throw new UpdateException('core.package.error.unknown');
        }
        if (is_link($dir)) {
            // A checkout linked in for development: only the link goes, never what it points to.
            @unlink($dir);
        } elseif ($there) {
            $this->ensureDir($this->workDir . '/backups/packages');
            if (!@rename($dir, $this->workDir . '/backups/packages/' . $kind . '-' . $id . '-' . date('Ymd-His'))) {
                SafeArchive::removeDir($dir);
            }
        }
        clearstatcache();
        if (is_link($dir) || is_dir($dir)) {
            throw new UpdateException('core.package.error.remove_failed', ['path' => $dir]);
        }

        $stmt = $this->db->prepare('DELETE FROM package WHERE kind = :kind AND id = :id');
        $stmt->execute(['kind' => $kind, 'id' => $id]);
    }

    /**
     * What an unpacked package is, after checking that it is one this
     * core can take.
     *
     * @return array{0: string, 1: string} kind and id
     */
    private function inspect(string $dir, string $version): array
    {
        $isExtension = is_file($dir . '/extension.json');
        $isTheme = is_file($dir . '/theme.json');
        if ($isExtension === $isTheme) {
            throw new UpdateException('core.package.error.manifest');
        }

        $kind = $isExtension ? 'extension' : 'theme';
        $manifest = json_decode((string) file_get_contents($dir . '/' . $kind . '.json'), true);
        $id = is_array($manifest) && is_string($manifest['id'] ?? null) ? $manifest['id'] : '';

        if (preg_match('/^[a-z][a-z0-9_]{1,31}$/', $id) !== 1 || $id === 'core') {
            throw new UpdateException('core.package.error.manifest');
        }
        if (in_array($id, self::SHIPPED[$kind], true)) {
            throw new UpdateException('core.package.error.shipped', ['id' => $id]);
        }
        // What the package says about itself has to match what the
        // release announced.
        if (($manifest['version'] ?? null) !== $version) {
            throw new UpdateException('core.update.error.version_mismatch');
        }

        // A package may name the oldest core it runs on. A development
        // checkout has no version and takes everything.
        $requires = is_string($manifest['requires'] ?? null) ? $manifest['requires'] : null;
        if ($requires !== null && $this->coreVersion !== '0.0.0' && version_compare($this->coreVersion, $requires, '<')) {
            throw new UpdateException('core.package.error.core_version', ['needed' => $requires, 'current' => $this->coreVersion]);
        }

        if ($kind === 'extension') {
            if (($manifest['api'] ?? null) !== App::API_VERSION) {
                throw new UpdateException('core.package.error.api', ['needed' => (string) ($manifest['api'] ?? '?'), 'provided' => App::API_VERSION]);
            }
            if (!is_file($dir . '/src/Extension.php')) {
                throw new UpdateException('core.package.error.manifest');
            }
        }

        return [$kind, $id];
    }

    /** Puts the new folder in place of the old one, which is kept as a backup. */
    private function swap(string $newDir, string $targetDir, string $label): void
    {
        $backup = null;

        if (is_dir($targetDir)) {
            $this->ensureDir($this->workDir . '/backups/packages');
            $backup = $this->workDir . '/backups/packages/' . $label . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
            if (!@rename($targetDir, $backup)) {
                throw new UpdateException('core.update.error.not_writable', ['path' => basename(dirname($targetDir)) . '/' . basename($targetDir)]);
            }
        }

        if (!@rename($newDir, $targetDir) && !$this->copyDir($newDir, $targetDir)) {
            // Put back what was there.
            SafeArchive::removeDir($targetDir);
            if ($backup !== null) {
                @rename($backup, $targetDir);
            }
            throw new UpdateException('core.update.error.not_writable', ['path' => basename(dirname($targetDir))]);
        }

        // Otherwise the server may go on running the old files for a while.
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /** For when rename() cannot move across file systems. */
    private function copyDir(string $from, string $to): bool
    {
        if (!@mkdir($to, 0755, true) && !is_dir($to)) {
            return false;
        }

        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $source = $from . '/' . $entry;
            $ok = is_dir($source) ? $this->copyDir($source, $to . '/' . $entry) : @copy($source, $to . '/' . $entry);
            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    private function requireMainSite(): void
    {
        if (!$this->mainSite) {
            throw new UpdateException('core.site.error.main_only');
        }
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new UpdateException('core.update.error.not_writable', ['path' => basename($dir)]);
        }
    }
}
