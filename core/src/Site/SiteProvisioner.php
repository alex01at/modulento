<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

use Dotenv\Exception\ExceptionInterface as DotenvException;
use Modulento\Core\Content\Pages;
use Modulento\Core\Extension\ExtensionManager;
use Modulento\Core\Install\Installer;
use Modulento\Core\Install\LegalPages;
use Modulento\Core\Install\Setup;
use Modulento\Core\Kernel;
use Modulento\Core\Support\BackupException;
use Modulento\Core\Support\Backups;
use Modulento\Core\Support\Database;
use Modulento\Core\Support\Locales;
use Modulento\Core\Support\PasswordPolicy;
use Modulento\Core\Support\SafeArchive;
use Modulento\Core\Support\Settings;
use Modulento\Core\Theme\ThemeManager;
use PDO;
use PDOException;
use Throwable;

/**
 * Sets up another site on this installation, moves it to other domains,
 * deletes it. A new site is put on the list last, so it either exists
 * completely or not at all. None of this can be done to the main site.
 */
final class SiteProvisioner
{
    /** The last backups of deleted sites, below the installation's root. */
    public const DELETED_DIR = Backups::DIR . '/sites';

    public function __construct(private Sites $sites)
    {
    }

    /**
     * @param Site $site id, domains and what it may use; the first domain is its address
     * @param string[] $mainDomains the main site's own domains, recorded with the first further site
     * @param array{host: string, port: string, name: string, user: string, pass: string} $database an empty one
     * @param array{name: string, email: string, password: string, locale: string, registration?: string} $setup
     *        registration: "closed" where strangers cannot create accounts themselves
     * @param string|null $app an extension to switch on right away
     * @throws SiteException
     */
    public function create(Site $site, array $mainDomains, array $database, array $setup, ?string $app = null, ?string $theme = null, bool $https = true): Site
    {
        $root = $this->sites->root();
        // Before anything is created: the id names a folder.
        $this->sites->add($site, $mainDomains, try: true);
        $domain = Sites::normalize($site->domains[0]);
        if (file_exists($site->dataDir())) {
            throw new SiteException('core.site.error.id');
        }
        if (trim($setup['name']) === '') {
            throw new SiteException('core.install.error.site_name');
        }
        if (filter_var($setup['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new SiteException('core.install.error.admin_email');
        }
        if (strlen($setup['password']) < PasswordPolicy::MIN_LENGTH) {
            throw new SiteException('core.install.error.admin_password');
        }
        if (($app !== null && !in_array($app, $site->extensions, true)) || ($theme !== null && !in_array($theme, $site->allowedThemes() ?? [], true))) {
            throw new SiteException('core.site.error.not_allowed');
        }

        try {
            $db = Database::connect($database);
        } catch (PDOException $e) {
            throw new SiteException('core.install.error.db_connect', ['reason' => $e->getMessage()]);
        }
        // Also what keeps two sites out of one database.
        if ($db->query('SHOW TABLES')->fetchColumn() !== false) {
            throw new SiteException('core.site.error.database_not_empty');
        }

        try {
            foreach (['', '/log', '/lang', '/cache/twig', '/uploads', '/backups'] as $dir) {
                if (!@mkdir($site->dataDir() . $dir, 0755, true) && !is_dir($site->dataDir() . $dir)) {
                    throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
                }
            }

            Setup::run($db, $root, trim($setup['name']), $setup['email'], $setup['password'], $setup['locale']);
            $settings = new Settings($db);
            $settings->set('core.registration', ($setup['registration'] ?? 'open') === 'closed' ? 'closed' : 'open');
            // Only the language asked for; others can be added in the settings.
            $locales = new Locales($settings, $root . '/core/lang');
            $locales->save($setup['locale'], [$setup['locale']]);
            LegalPages::create(new Pages($db, $locales), $root, $locales->default(), trim($setup['name']), $setup['email']);
            if ($app !== null) {
                (new ExtensionManager($db, $root . '/extensions', $site->allowedExtensions()))->enable($app);
            }
            if ($theme !== null) {
                (new ThemeManager($root . '/themes', $settings, $site->allowedThemes()))->activate($theme);
            }

            $env = Installer::envFile([
                'APP_ENV' => 'prod',
                'APP_URL' => ($https ? 'https://' : 'http://') . $domain,
                'APP_NAME' => trim($setup['name']),
                'CRON_TOKEN' => bin2hex(random_bytes(24)),
                'DB_HOST' => $database['host'],
                'DB_PORT' => $database['port'],
                'DB_NAME' => $database['name'],
                'DB_USER' => $database['user'],
                'DB_PASS' => $database['pass'],
            ]);
            $before = umask(0077);
            $written = @file_put_contents($site->envFile(), $env) === strlen($env);
            umask($before);
            if (!$written) {
                throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
            }
            @chmod($site->envFile(), 0600);

            $this->sites->add($site, $mainDomains);
        } catch (Throwable $e) {
            $this->undo($site, $db);
            if ($e instanceof SiteException) {
                throw $e;
            }
            error_log('Setting up a site failed: ' . $e);

            throw new SiteException('core.install.error.setup', ['reason' => $e->getMessage()]);
        }

        return $this->sites->find($site->id) ?? $site;
    }

    /**
     * Gives a site other domains. The first one is its address, which its
     * links and the sender of its mails follow.
     *
     * @param string[] $domains
     * @throws SiteException
     */
    public function changeDomains(Site $site, array $domains, bool $https): Site
    {
        $this->refuseMain($site);
        $changed = new Site($site->id, $site->root, $domains, $site->locked, $site->extensions, $site->themes);
        $this->sites->save($changed);

        try {
            $this->writeAddress($site, ($https ? 'https://' : 'http://') . Sites::normalize($domains[0]));
        } catch (SiteException $e) {
            $this->sites->save($site);

            throw $e;
        }

        return $this->sites->find($site->id) ?? $changed;
    }

    /**
     * Deletes a locked site with its folder and, only if asked to, the
     * tables in its database. A last backup is put into DELETED_DIR first;
     * without one nothing is deleted, unless $backup says that is wanted
     * (the database may be gone already).
     *
     * The site stays on the list, locked, until everything worked, so a
     * failed attempt can be repeated.
     *
     * @return array{backup: ?string, left: ?string} the backup's name; a folder that could not be removed
     * @throws SiteException|BackupException
     */
    public function delete(Site $site, bool $dropTables, bool $backup = true): array
    {
        $this->refuseMain($site);
        // As it is on record now, not as the caller remembers it.
        $site = $this->sites->others()[$site->id] ?? throw new SiteException('core.site.error.id');
        if (!$site->locked) {
            throw new SiteException('core.site.error.not_locked');
        }
        if ($dropTables && $this->sharesDatabase($site)) {
            throw new SiteException('core.site.error.shared_database');
        }

        $db = null;
        if ($backup || $dropTables) {
            try {
                $db = (new SiteUpdates($this->sites))->connect($site);
            } catch (PDOException $e) {
                throw new SiteException('core.install.error.db_connect', ['reason' => $e->getMessage()]);
            }
        }

        $name = $backup ? $this->keepLastBackup($site, $db) : null;
        if ($dropTables) {
            try {
                self::dropTables($db);
            } catch (PDOException $e) {
                throw new SiteException('core.site.error.drop_tables', ['reason' => $e->getMessage()]);
            }
        }

        // Out of the way in one step; what cannot be removed afterwards
        // belongs to no site any more. An id never starts with a dot.
        $trash = dirname($site->dataDir()) . '/.deleted-' . $site->id . '-' . bin2hex(random_bytes(4));
        $moved = is_dir($site->dataDir());
        if ($moved && !@rename($site->dataDir(), $trash)) {
            throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
        }
        try {
            $this->sites->remove($site->id);
        } catch (Throwable $e) {
            if ($moved) {
                @rename($trash, $site->dataDir());
            }

            throw $e;
        }
        SafeArchive::removeDir($trash);
        clearstatcache();

        return ['backup' => $name, 'left' => is_dir($trash) ? 'var/sites/' . basename($trash) : null];
    }

    /**
     * Whether another site of this installation names the same database.
     * Only by name: the same one can be reached under several hosts. A
     * settings file that cannot be read may name it as well.
     */
    public function sharesDatabase(Site $site): bool
    {
        $root = $this->sites->root();
        try {
            $name = (string) Kernel::config($root, $site)['db']['name'];
            foreach ($this->sites->all() as $other) {
                if ($other->id !== $site->id && strcasecmp($name, (string) Kernel::config($root, $other)['db']['name']) === 0) {
                    return true;
                }
            }
        } catch (DotenvException) {
            return true;
        }

        return false;
    }

    private function refuseMain(Site $site): void
    {
        if ($site->isMain()) {
            throw new SiteException('core.site.error.main_site');
        }
    }

    private function keepLastBackup(Site $site, PDO $db): string
    {
        $dir = $this->sites->root() . '/' . self::DELETED_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new SiteException('core.site.error.not_writable', ['path' => self::DELETED_DIR]);
        }

        $backups = Backups::of($site, $db);
        $made = $backups->create();
        $name = $site->id . '-' . substr($made, strlen('backup-'), -strlen('.zip')) . '-' . bin2hex(random_bytes(3)) . '.zip';
        if (!@rename((string) $backups->path($made), $dir . '/' . $name)) {
            throw new SiteException('core.site.error.not_writable', ['path' => self::DELETED_DIR]);
        }

        return $name;
    }

    /** Changes the one line; whatever else the operator put into the file stays. */
    private function writeAddress(Site $site, string $url): void
    {
        $file = $site->envFile();
        $old = is_file($file) ? @file_get_contents($file) : false;
        if ($old === false) {
            throw new SiteException('core.site.error.no_settings');
        }

        $line = rtrim(Installer::envFile(['APP_URL' => $url]), "\n");
        $new = preg_replace_callback('/^[ \t]*(?:export[ \t]+)?APP_URL[ \t]*=.*$/m', static fn (): string => $line, $old, -1, $count);
        if ($count === 0) {
            $new = rtrim($old, "\n") . "\n" . $line . "\n";
        }

        $tmp = $file . '.' . bin2hex(random_bytes(6));
        // Closed to others before the passwords go in.
        $written = @touch($tmp) && @chmod($tmp, 0600) && @file_put_contents($tmp, $new) === strlen((string) $new) && @rename($tmp, $file);
        if (!$written) {
            @unlink($tmp);

            throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
        }
    }

    private static function dropTables(PDO $db): void
    {
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $db->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
        }
    }

    /** Back to before create(): the database was empty then, and the folder did not exist. */
    private function undo(Site $site, PDO $db): void
    {
        try {
            self::dropTables($db);
        } catch (Throwable $e) {
            error_log('Undoing a failed site setup: ' . $e);
        }
        SafeArchive::removeDir($site->dataDir());
    }
}
