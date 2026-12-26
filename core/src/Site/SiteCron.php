<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

use Modulento\Core\Kernel;
use Throwable;

/**
 * The scheduled tasks of the other sites, started by the main site's cron
 * so that one cron job is enough. Whoever waited longest comes first, and
 * after a while the rest is left to the next run.
 */
final class SiteCron
{
    public const SECONDS = 45;

    public function __construct(private Sites $sites, private int $seconds = self::SECONDS)
    {
    }

    /** @return array<string, array<string, string>> site id => task name => "ok" or the error message */
    public function run(): array
    {
        if (!$this->sites->active()) {
            return [];
        }

        $waiting = array_filter($this->sites->others(), static fn (Site $site): bool => !$site->locked);
        $last = static fn (Site $site): int => (int) @filemtime($site->dataDir() . '/cron-last');
        clearstatcache();
        uasort($waiting, static fn (Site $a, Site $b): int => $last($a) <=> $last($b));

        $results = [];
        $start = microtime(true);
        foreach ($waiting as $id => $site) {
            if (microtime(true) - $start >= $this->seconds) {
                break;
            }
            // Before the work, so that a site that breaks this run is not
            // the first one again in the next.
            @touch($site->dataDir() . '/cron-last');

            try {
                if (!(new SiteUpdates($this->sites))->migrateUnlessFailed($site)) {
                    $results[$id] = ['database update' => 'pending'];
                    continue;
                }
                $app = Kernel::boot($this->sites->root(), web: false, site: $site);
                $results[$id] = $app->scheduler->runDue($app);
            } catch (Throwable $e) {
                error_log("Cron of site \"{$id}\" failed: " . $e);
                $results[$id] = ['start' => $e->getMessage()];
            }
        }

        return $results;
    }
}
