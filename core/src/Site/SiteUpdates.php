<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

use Dotenv\Exception\ExceptionInterface as DotenvException;
use Modulento\Core\App;
use Modulento\Core\Extension\ExtensionManager;
use Modulento\Core\Kernel;
use Modulento\Core\Support\Database;
use Modulento\Core\Support\DatabaseDump;
use Modulento\Core\Support\Migrator;
use Modulento\Core\Support\Settings;
use Modulento\Core\Support\Translator;
use Modulento\Core\Support\Updater;
use Modulento\Core\Theme\ThemeManager;
use PDO;
use Throwable;
use ZipArchive;

/**
 * Brings the databases of the other sites up to the code, one at a time.
 * Until then such a site answers 503 (Kernel::boot()), so nothing is
 * written between its backup and its migration.
 *
 * There is no way back for a single site: the code is shared. A site whose
 * migration fails stays closed until it succeeds; the others carry on.
 */
final class SiteUpdates
{
    private const KEEP_BACKUPS = 3;

    public function __construct(private Sites $sites)
    {
    }

    /** @return list<array{id: string, domain: string, state: string, pending: int, error: ?string}> state: current, pending, failed, unreachable */
    public function overview(?Translator $translator = null): array
    {
        $rows = [];
        foreach ($this->sites->others() as $site) {
            $row = ['id' => $site->id, 'domain' => $site->domains[0] ?? '', 'state' => 'current', 'pending' => 0, 'error' => null];
            try {
                $row['pending'] = Migrator::pending($this->connect($site), $this->sites->root());
                if ($row['pending'] > 0) {
                    $row['error'] = $this->failure($site)['message'] ?? null;
                    $row['state'] = $row['error'] !== null ? 'failed' : 'pending';
                }
            } catch (Throwable $e) {
                $row['state'] = 'unreachable';
                $row['error'] = $e instanceof SiteException && $translator !== null ? $translator->trans($e->messageKey, $e->params) : $e->getMessage();
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Where an administrator goes after installing or updating a package: a
     * site it closed is only opened again on the Updates page (or by cron).
     */
    public static function pageAfterInstall(App $app, string $page): string
    {
        $waiting = array_filter(
            (new self(new Sites($app->config['app']['root'])))->overview(),
            static fn (array $row): bool => $row['pending'] > 0
        );

        return $waiting !== [] && $app->auth->can('core.update.manage') ? '/admin/updates' : $page;
    }

    /**
     * Backs up the site's database and runs what is pending for it.
     *
     * @return array{ok: bool, applied: int, error: ?string}
     */
    public function migrate(Site $site): array
    {
        $root = $this->sites->root();

        try {
            $db = $this->connect($site);
            $lock = Database::lockName($db, 'migrate');
            if ((int) $db->query("SELECT GET_LOCK('{$lock}', 0)")->fetchColumn() !== 1) {
                return ['ok' => false, 'applied' => 0, 'error' => 'busy'];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'applied' => 0, 'error' => $e->getMessage()];
        }

        try {
            if (Updater::isCopying($root)) {
                return ['ok' => false, 'applied' => 0, 'error' => 'busy'];
            }
            if (Migrator::pending($db, $root) === 0) {
                @unlink($this->failureFile($site));

                return ['ok' => true, 'applied' => 0, 'error' => null];
            }

            @set_time_limit(0);
            ignore_user_abort(true);

            // The backup of the first attempt is the one worth keeping: a
            // later one would hold a half-changed database.
            if ($this->failure($site) === null) {
                $this->backup($site, $db);
            }
            $applied = array_sum(array_map('count', Migrator::runAll($db, $root)));
            $this->recordVersions($db);
            @unlink($this->failureFile($site));

            return ['ok' => true, 'applied' => $applied, 'error' => null];
        } catch (Throwable $e) {
            error_log("Database update of site \"{$site->id}\" failed: " . $e);
            @file_put_contents($this->failureFile($site), json_encode(
                ['message' => $e->getMessage(), 'code' => $this->codeStamp()],
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            ));

            return ['ok' => false, 'applied' => 0, 'error' => $e->getMessage()];
        } finally {
            $db->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    /** For cron: the same, but not again and again while the code that failed is still the one in place. */
    public function migrateUnlessFailed(Site $site): bool
    {
        if (Migrator::pending($this->connect($site), $this->sites->root()) === 0) {
            return true;
        }
        $failure = $this->failure($site);

        return ($failure === null || $failure['code'] !== $this->codeStamp()) && $this->migrate($site)['ok'];
    }

    /**
     * The sites that use an extension or theme. One whose database does not
     * answer counts as well: it might.
     *
     * @return string[] their domains
     */
    public function usedBy(string $kind, string $id): array
    {
        $users = [];
        foreach ($this->sites->others() as $site) {
            try {
                $db = $this->connect($site);
                $used = $kind === 'extension'
                    ? in_array($id, (new ExtensionManager($db, $this->sites->root() . '/extensions'))->enabledIds(), true)
                    : (new Settings($db))->get(ThemeManager::SETTING) === $id;
            } catch (Throwable) {
                $used = true;
            }
            if ($used) {
                $users[] = $site->domains[0] ?? $site->id;
            }
        }

        return $users;
    }

    /** The database of a site, also of one that is locked or waits for its update. */
    public function connect(Site $site): PDO
    {
        try {
            $config = Kernel::config($this->sites->root(), $site)['db'];
        } catch (DotenvException) {
            // Without the original message: it quotes the line, and that may be the password's.
            throw new SiteException('core.site.error.settings_file', ['path' => 'var/sites/' . $site->id . '/.env']);
        }
        if ($config['name'] === '') {
            throw new SiteException('core.site.error.no_settings');
        }

        return Database::connect($config);
    }

    private function backup(Site $site, PDO $db): void
    {
        $dir = $site->dataDir() . '/backups';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
        }

        $dump = $dir . '/.database-' . bin2hex(random_bytes(8)) . '.sql';
        $path = $dir . '/before-update-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.zip';
        try {
            (new DatabaseDump($db))->toFile($dump);
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true || !$zip->addFile($dump, 'database.sql') || !$zip->close()) {
                throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
            }
        } finally {
            @unlink($dump);
        }

        $files = glob($dir . '/before-update-*.zip') ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - self::KEEP_BACKUPS)) as $file) {
            @unlink($file);
        }
    }

    /** The version recorded when an extension was switched on would otherwise stay the old one. */
    private function recordVersions(PDO $db): void
    {
        $extensions = new ExtensionManager($db, $this->sites->root() . '/extensions');
        $update = $db->prepare('UPDATE extension SET version = :version WHERE id = :id');
        foreach ($extensions->enabledIds() as $id) {
            $manifest = $extensions->discover()[$id] ?? null;
            if ($manifest !== null) {
                $update->execute(['version' => $manifest->version, 'id' => $id]);
            }
        }
    }

    private function failureFile(Site $site): string
    {
        return $site->dataDir() . '/update-failed.json';
    }

    /** @return array{message: string, code: string}|null */
    private function failure(Site $site): ?array
    {
        $file = $this->failureFile($site);
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? ['message' => (string) ($data['message'] ?? ''), 'code' => (string) ($data['code'] ?? '')] : null;
    }

    /** Changes whenever any migration file does. */
    private function codeStamp(): string
    {
        $root = $this->sites->root();
        $files = [...(glob($root . '/core/migrations/*.sql') ?: []), ...(glob($root . '/extensions/*/migrations/*.sql') ?: [])];

        return hash('sha256', implode("\n", array_map(static fn (string $file): string => $file . '|' . hash_file('sha256', $file), $files)));
    }
}
