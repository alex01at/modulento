<?php

declare(strict_types=1);

// Called once a minute by the system cron:
//   * * * * * php /path/to/modulento/bin/cron.php >> /path/to/modulento/var/log/cron.log 2>&1
// It lives outside the web root and refuses any non-CLI call, so nobody
// can trigger scheduled work through a URL.

use Modulento\Core\Kernel;
use Modulento\Core\Site\SiteCron;
use Modulento\Core\Site\Sites;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);

require $root . '/vendor/autoload.php';

$app = Kernel::boot($root, web: false);
$failed = false;

foreach ($app->scheduler->runDue($app) as $name => $result) {
    echo date('c') . " {$name}: {$result}\n";
    $failed = $failed || $result !== 'ok';
}

// The other sites of this installation, if there are any.
foreach ((new SiteCron(new Sites($root)))->run() as $site => $results) {
    foreach ($results as $name => $result) {
        echo date('c') . " [{$site}] {$name}: {$result}\n";
        $failed = $failed || $result !== 'ok';
    }
}

exit($failed ? 1 : 0);
