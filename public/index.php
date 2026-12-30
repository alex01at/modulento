<?php

declare(strict_types=1);

// The PHP built-in dev server (php -S ... public/index.php) invokes this
// script for every request. Returning false lets it serve a real file
// (assets) directly. Apache doesn't use this file as a router, so this has
// no effect in production - public/.htaccess handles it there.
if (PHP_SAPI === 'cli-server') {
    $requestedFile = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_file($requestedFile)) {
        return false;
    }
}

use Modulento\Core\Install\Installer;
use Modulento\Core\Kernel;
use Modulento\Core\NotConfiguredException;
use Modulento\Core\Site\DomainCheck;
use Modulento\Core\Site\SiteUnavailableException;
use Modulento\Core\Site\Sites;
use Modulento\Core\Support\ClientIp;
use Modulento\Core\Support\SecurityHeaders;

$root = dirname(__DIR__);

// vendor/ is part of a release package but not of the source code, so this
// is what someone sees who uploaded GitHub's "Download ZIP" instead.
if (!is_file($root . '/vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Modulento: the folder vendor/ is missing.\n\n"
        . "This is the source code, not a release package. Upload modulento-<version>.zip\n"
        . "from the project's Releases page instead, or run \"composer install\" here.\n";
    return;
}

require $root . '/vendor/autoload.php';

// Errors never reach the visitor; they go to the log.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', $root . '/var/log/php-error.log');
error_reporting(E_ALL);

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
SecurityHeaders::send();
// Behind a proxy Kernel::prepareRequest() decides again, it knows TRUSTED_PROXIES.
if (ClientIp::isHttps($_SERVER, [])) {
    header('Strict-Transport-Security: max-age=31536000');
} else {
    unset($_SERVER['HTTPS']);
}

try {
    if (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) === DomainCheck::PATH && ($word = DomainCheck::answer($root)) !== null) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $word;
        return;
    }
    $site = (new Sites($root))->resolve((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($site === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo '404 - Unknown domain';
        return;
    }
    if (!$site->isMain()) {
        ini_set('error_log', $site->dataDir() . '/log/php-error.log');
    }
    $app = Kernel::boot($root, web: true, site: $site);
    if ($app->config['app']['env'] === 'dev') {
        ini_set('display_errors', '1');
    }
    // The mark that keeps the setup page shut should .env ever go missing.
    if ($site->isMain() && !is_file($root . '/var/installed')) {
        @touch($root . '/var/installed');
    }
    $redirect = $app->redirect;
    if ($redirect !== null) {
        header('Location: ' . $redirect, true, 301);
    } else {
        $app->router->dispatch($_SERVER['REQUEST_METHOD'], $app->path);
    }
} catch (NotConfiguredException $e) {
    // No database settings yet: every request goes to the setup page.
    (new Installer($root))->handle($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
} catch (SiteUnavailableException $e) {
    error_log($e->getMessage());
    http_response_code(503);
    header('Retry-After: 300');
    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=utf-8');
    echo "503\n\nDiese Website wird gerade gewartet. Bitte versuche es in ein paar Minuten noch einmal.\n"
        . "This website is under maintenance. Please try again in a few minutes.\n";
} catch (Throwable $e) {
    error_log((string) $e);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo '500 - Internal error';
}
