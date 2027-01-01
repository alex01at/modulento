<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Modulento\Core\Site\Site;

// Must match Database::connect()'s `SET time_zone = '+00:00'` - PHP and
// MariaDB have to agree on one clock for every deadline the scheduler and
// later the order flows compute.
date_default_timezone_set('UTC');

$root = dirname(__DIR__);

// Kernel::config() names the site; whoever loads this file directly gets the
// main one.
$site ??= Site::main($root);

if (file_exists($root . '/.env') && $site->isMain()) {
    Dotenv::createImmutable($root)->load();
}
$env = $_ENV;

// Another site's settings never go through $_ENV: that keeps the first value
// it is given, and one cron run opens several sites. What only the operator
// of the installation may use - update token, license server - stays out.
if (!$site->isMain()) {
    $parse = static fn (string $file): array => is_file($file) ? Dotenv::parse((string) file_get_contents($file)) : [];
    $main = $parse($root . '/.env');
    $env = array_intersect_key($main, ['TRUSTED_PROXIES' => true]) + $parse($site->envFile());
    $env['UPDATE_REPO'] = $env['UPDATE_TOKEN'] = $env['LICENSE_SERVER_URL'] = $env['PACKAGE_SOURCES'] = '';
}
$data = $site->dataDir();

return [
    'site' => $site,
    'app' => [
        'env' => $env['APP_ENV'] ?? 'prod',
        'url' => rtrim($env['APP_URL'] ?? '', '/'),
        'name' => $env['APP_NAME'] ?? 'Modulento',
        // Lets a cron service call /cron/<token> where the hosting panel
        // cannot run bin/cron.php itself. Empty switches that URL off.
        'cron_token' => $env['CRON_TOKEN'] ?? '',
        'root' => $root,
        // Everything that belongs to this site alone, see Site\Site.
        'data' => $data,
        'uploads' => $data . '/uploads',
        // The key that API keys of payment services are encrypted with in
        // the database. Created on first need; belongs to every backup.
        'secret_key' => $data . '/secret.key',
        // Addresses or networks of reverse proxies in front of this site.
        // Only requests from these may name the visitor in X-Forwarded-For.
        'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', $env['TRUSTED_PROXIES'] ?? '')))),
    ],
    'mail' => [
        // Sender address; without one, noreply@<host of APP_URL>.
        'from' => ($env['MAIL_FROM'] ?? '') !== ''
            ? $env['MAIL_FROM']
            : 'noreply@' . (parse_url($env['APP_URL'] ?? '', PHP_URL_HOST) ?: 'localhost'),
        // "dev" never sends: mails are appended to the log file instead. On
        // the main site it counts for every other one too.
        'transport' => in_array('dev', [$env['APP_ENV'] ?? 'prod', $main['APP_ENV'] ?? 'prod'], true) ? 'log' : 'mail',
        'log_path' => $data . '/log/mail.log',
    ],
    'update' => [
        // "owner/name" of the GitHub repository whose releases are
        // installed from the administration; empty switches updates off.
        'repo' => $env['UPDATE_REPO'] ?? 'alex01at/modulento',
        'token' => $env['UPDATE_TOKEN'] ?? '',
        // Base address of a license server a "license:<product>" package
        // (Package\Packages::isLicensedRepo()) gets its releases from.
        // Also the Shop and the news in the administration. Empty: none of
        // these. Without the line - the web installer used to leave it out -
        // it is the official one, unless updates come from somewhere else.
        'license_server' => rtrim($env['LICENSE_SERVER_URL']
            ?? (($env['UPDATE_REPO'] ?? 'alex01at/modulento') === 'alex01at/modulento' ? 'https://server.modulento.com' : ''), '/'),
    ],
    'packages' => [
        // Repositories extensions and themes may be installed from, as
        // comma-separated patterns ("owner/*", "owner/name"). Without the
        // setting: every repository of the owner of UPDATE_REPO.
        'sources' => array_values(array_filter(array_map('trim', explode(',', $env['PACKAGE_SOURCES']
            ?? (str_contains($env['UPDATE_REPO'] ?? 'alex01at/modulento', '/') ? explode('/', $env['UPDATE_REPO'] ?? 'alex01at/modulento')[0] . '/*' : ''))))),
    ],
    'db' => [
        'host' => $env['DB_HOST'] ?? '127.0.0.1',
        'port' => $env['DB_PORT'] ?? '3306',
        'name' => $env['DB_NAME'] ?? '',
        'user' => $env['DB_USER'] ?? '',
        'pass' => $env['DB_PASS'] ?? '',
    ],
];
