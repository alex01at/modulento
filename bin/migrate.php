<?php

declare(strict_types=1);

use Modulento\Core\Kernel;
use Modulento\Core\Site\Sites;
use Modulento\Core\Site\SiteUpdates;
use Modulento\Core\Support\Database;
use Modulento\Core\Support\Migrator;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);

require $root . '/vendor/autoload.php';

$config = Kernel::config($root);

foreach (Migrator::runAll(Database::connect($config['db']), $root) as $source => $filenames) {
    foreach ($filenames as $filename) {
        echo "{$source}: {$filename}\n";
    }
}

$sites = new Sites($root);
$failed = false;
foreach ($sites->others() as $site) {
    $result = (new SiteUpdates($sites))->migrate($site);
    $failed = $failed || !$result['ok'];
    if (!$result['ok'] || $result['applied'] > 0) {
        echo "[{$site->id}] " . ($result['ok'] ? "{$result['applied']} applied" : "failed: {$result['error']}") . "\n";
    }
}

echo $failed ? "Not all sites are up to date.\n" : "Done.\n";
exit($failed ? 1 : 0);
