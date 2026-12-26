<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

use Modulento\Core\Extension\ExtensionManager;
use Modulento\Core\Install\Installer;
use Modulento\Core\Install\Setup;
use Modulento\Core\Support\Database;
use Modulento\Core\Support\PasswordPolicy;
use Modulento\Core\Support\SafeArchive;
use Modulento\Core\Support\Settings;
use Modulento\Core\Theme\ThemeManager;
use PDO;
use PDOException;
use Throwable;

/**
 * Sets up another site on this installation: checks its database, fills it,
 * writes its settings file. The site is put on the list last, so it either
 * exists completely or not at all.
 */
final class SiteProvisioner
{
    public function __construct(private Sites $sites)
    {
    }

    /**
     * @param Site $site id, domains and what it may use; the first domain is its address
     * @param string[] $mainDomains the main site's own domains, recorded with the first further site
     * @param array{host: string, port: string, name: string, user: string, pass: string} $database an empty one
     * @param array{name: string, email: string, password: string, locale: string} $setup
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
            if ($app !== null) {
                (new ExtensionManager($db, $root . '/extensions', $site->allowedExtensions()))->enable($app);
            }
            if ($theme !== null) {
                (new ThemeManager($root . '/themes', new Settings($db), $site->allowedThemes()))->activate($theme);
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
            if (@file_put_contents($site->envFile(), $env) !== strlen($env)) {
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

    /** Back to before create(): the database was empty then, and the folder did not exist. */
    private function undo(Site $site, PDO $db): void
    {
        try {
            $db->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
                $db->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
            }
        } catch (Throwable $e) {
            error_log('Undoing a failed site setup: ' . $e);
        }
        SafeArchive::removeDir($site->dataDir());
    }
}
