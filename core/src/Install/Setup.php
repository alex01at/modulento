<?php

declare(strict_types=1);

namespace Modulento\Core\Install;

use Modulento\Core\Support\AdminAccount;
use Modulento\Core\Support\Locales;
use Modulento\Core\Support\Migrator;
use Modulento\Core\Support\Modules;
use Modulento\Core\Support\Settings;
use Modulento\Core\Support\Translator;
use PDO;

/** Fills an empty database: tables, first administrator, basic settings. Shared by the web installer and Site\SiteProvisioner. */
final class Setup
{
    public static function run(PDO $db, string $root, string $siteName, string $adminEmail, #[\SensitiveParameter] string $adminPassword, string $locale): void
    {
        Migrator::run($db, 'core', $root . '/core/migrations');
        AdminAccount::create($db, $adminEmail, $adminPassword, $locale);

        // The language chosen here becomes the site's default; every
        // shipped language starts enabled.
        $settings = new Settings($db);
        $settings->set('core.site_name', $siteName);
        (new Locales($settings, $root . '/core/lang'))->save($locale, Translator::localesIn($root . '/core/lang'));
        (new Modules($settings))->save(array_diff(array_keys(Modules::ALL), Modules::OFF_BY_DEFAULT));
    }
}
