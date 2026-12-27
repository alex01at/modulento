<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\App;
use PDO;

/**
 * The data behind the core's own admin-dashboard tiles (registered
 * with App::adminDashboard in Kernel::registerCore()) - split out of
 * AdminController so each tile is an ordinary entry in the same catalog as
 * an extension's own tiles, not a special case.
 */
final class CoreDashboard
{
    /** Menu entries with a line of their own on the dashboard: "core.admin.overview.desc.<name>". */
    private const DESCRIBED = [
        'settings', 'translations', 'payments', 'pages', 'widgets', 'media',
        'requests', 'offer-page', 'menu', 'design', 'badwords', 'orders',
        'messages', 'withdrawals', 'reviews', 'account-ratings', 'reports', 'offers',
        'categories', 'custom-fields', 'providers', 'accounts', 'roles', 'extensions',
        'modules', 'dashboard-layout', 'themes', 'shop', 'demo-data', 'tasks',
        'updates', 'backup', 'export', 'docs', 'credits', 'support',
        'handbook',
    ];

    /** What the core itself adds to the cards, the key figures (AdminOverview) and the charts. */
    public static function registerOverview(App $app): void
    {
        $overview = $app->adminOverview;
        foreach (self::DESCRIBED as $name) {
            $path = $name === 'handbook' ? '/handbook' : '/admin/' . $name;
            $overview->addCard($path, 'core.admin.overview.desc.' . $name);
        }
        // One round of counting serves every card and the figure.
        $queue = null;
        $pending = function (App $app) use (&$queue): array {
            return $queue ??= array_column(self::actionQueue($app), 'pending', 'path');
        };
        foreach (['providers', 'offers', 'requests', 'messages', 'reports'] as $name) {
            $overview->addCard('/admin/' . $name, null, function (App $app) use ($pending, $name): ?array {
                $count = $pending($app)['/admin/' . $name] ?? 0;

                return $count > 0 ? ['label_key' => 'core.admin.overview.open', 'replace' => ['count' => $count], 'tone' => 'error'] : null;
            });
        }
        // Reads what the last check found; asking again is systemHealth()'s job.
        $overview->addCard('/admin/updates', null, function (App $app): ?array {
            $count = ($app->config['update']['repo'] ?? '') !== '' ? count((new UpdateChecks($app))->available()) : 0;

            return $count > 0 ? ['label_key' => 'core.admin.overview.available', 'replace' => ['count' => $count], 'tone' => 'info'] : null;
        });

        $overview->addFigure('core.accounts', null, '/admin/accounts', 'core.accounts.manage', function (App $app): array {
            $count = $app->accounts->list('', 1, 1)['total'];

            return ['label_key' => 'core.admin.overview.accounts' . ($count === 1 ? '_one' : ''), 'replace' => ['count' => $count], 'value' => $count, 'caption_key' => 'core.admin.overview.caption.accounts'];
        });
        $overview->addFigure('core.pages', null, '/admin/pages', 'core.pages.manage', function (App $app): array {
            $count = count($app->pages->all());

            return ['label_key' => 'core.admin.overview.pages' . ($count === 1 ? '_one' : ''), 'replace' => ['count' => $count], 'value' => $count, 'caption_key' => 'core.admin.overview.caption.pages'];
        });
        $overview->addFigure('core.pending', null, '/admin/notices', 'core.admin.access', function (App $app) use ($pending): ?array {
            $count = array_sum($pending($app));

            return $count > 0 ? ['label_key' => 'core.admin.overview.pending' . ($count === 1 ? '_one' : ''), 'replace' => ['count' => $count], 'value' => $count, 'caption_key' => 'core.admin.overview.caption.pending'] : null;
        });
    }

    /** @return array<string, mixed> new accounts per month, see AdminChart::prepare() */
    public static function accountsChart(App $app): array
    {
        return $app->auth->can('core.accounts.manage')
            ? self::perMonth($app, 'account', 'core.admin.dashboard.chart.accounts', '/admin/accounts')
            : [];
    }

    /** @return array<string, mixed> orders per month, see AdminChart::prepare() */
    public static function ordersChart(App $app): array
    {
        return $app->auth->can('core.orders.manage') && $app->hasOrderFlow()
            ? self::perMonth($app, 'orders', 'core.admin.dashboard.chart.orders', '/admin/orders')
            : [];
    }

    /** @param string $table one of the core's own, never input */
    private static function perMonth(App $app, string $table, string $labelKey, string $path): array
    {
        $months = AdminChart::months();
        $rows = $app->db->prepare("SELECT created_at FROM {$table} WHERE created_at >= :start");
        $rows->execute(['start' => $months[0] . '-01 00:00:00']);

        return AdminChart::prepare($app, $labelKey, [
            'months' => $months, 'path' => $path, 'link_key' => 'core.admin.dashboard.all_orders',
            'series' => [['label_key' => $labelKey, 'values' => AdminChart::countPerMonth($months, $rows->fetchAll(PDO::FETCH_COLUMN))]],
        ]);
    }

    /**
     * Figures for the areas the account may manage, filtered to the ones
     * actually waiting for a decision - an empty array hides the tile
     * entirely once nothing needs attention.
     *
     * @return array<int, array{id: string, label_key: string, path: string, total: int, pending: int}>
     */
    public static function actionQueue(App $app): array
    {
        $stats = [];

        if ($app->auth->can('core.providers.manage')) {
            $counts = $app->providers->counts();
            $stats[] = ['id' => 'providers', 'label_key' => 'core.admin.menu.providers', 'path' => '/admin/providers',
                'total' => array_sum($counts), 'pending' => $counts['pending'] ?? 0];
        }
        if ($app->auth->can('core.offers.manage')) {
            $counts = $app->offers->counts();
            $stats[] = ['id' => 'offers', 'label_key' => 'core.admin.menu.offers', 'path' => '/admin/offers',
                'total' => array_sum($counts), 'pending' => $counts['pending'] ?? 0];
        }
        if ($app->modules->enabled('requests') && $app->auth->can('core.requests.manage')) {
            $counts = $app->requests->counts();
            $stats[] = ['id' => 'requests', 'label_key' => 'core.admin.menu.requests', 'path' => '/admin/requests',
                'total' => array_sum($counts), 'pending' => $counts['pending'] ?? 0];
        }
        if ($app->auth->can('core.orders.manage')) {
            $stats[] = ['id' => 'orders', 'label_key' => 'core.admin.menu.orders', 'path' => '/admin/orders',
                'total' => array_sum($app->orders->counts()), 'pending' => null];
        }
        if ($app->auth->can('core.messages.manage')) {
            $stats[] = ['id' => 'messages', 'label_key' => 'core.admin.menu.messages', 'path' => '/admin/messages',
                'total' => $app->orders->messageCount() + $app->offerMessages->messageCount(),
                'pending' => $app->orders->flaggedMessageCount() + $app->offerMessages->flaggedCount()];
        }
        if ($app->auth->can('core.media.manage')) {
            $stats[] = ['id' => 'media', 'label_key' => 'core.admin.menu.media', 'path' => '/admin/media',
                'total' => $app->media->list(1, 1)['total'], 'pending' => null];
        }
        if ($app->auth->can('core.accounts.manage')) {
            $stats[] = ['id' => 'accounts', 'label_key' => 'core.admin.menu.accounts', 'path' => '/admin/accounts',
                'total' => $app->accounts->list('', 1, 1)['total'], 'pending' => null];
        }
        if ($app->modules->enabled('reviews') && $app->auth->can('core.reviews.manage')) {
            $stats[] = ['id' => 'reviews', 'label_key' => 'core.admin.menu.reviews', 'path' => '/admin/reviews',
                'total' => $app->reviews->listAll(null, 1, 1)['total'], 'pending' => null];
        }
        if ($app->modules->enabled('reports') && $app->auth->can('core.reports.manage')) {
            $stats[] = ['id' => 'reports', 'label_key' => 'core.admin.menu.reports', 'path' => '/admin/reports',
                'total' => $app->reports->list(1, 1)['total'], 'pending' => $app->reports->openCount()];
        }

        return array_values(array_filter($stats, fn (array $stat) => $stat['pending'] !== null && $stat['pending'] > 0));
    }

    /** Same list as actionQueue(), wrapped for the tile's own template/the "empty hides it" convention - the banner in index.twig uses actionQueue() directly, independent of this tile's own show/hide setting. */
    public static function actionQueueTile(App $app): array
    {
        $stats = self::actionQueue($app);

        return $stats !== [] ? ['stats' => $stats] : [];
    }

    /** @return array{orders: list<array<string, mixed>>} leer, ohne core.orders.manage oder ohne Bestellungen */
    public static function recentOrders(App $app): array
    {
        if (!$app->auth->can('core.orders.manage') || !$app->hasOrderFlow()) {
            return [];
        }

        $orders = array_map(
            fn (array $order) => $order + ['path' => '/admin/orders/' . $order['id']],
            $app->orders->list('admin', null, null, 1, 5)['rows']
        );

        return $orders !== [] ? ['orders' => $orders] : [];
    }

    /** @return array{actions: list<array{label_key: string, path: string}>} */
    public static function quickActions(App $app): array
    {
        $actions = array_values(array_filter([
            ['label_key' => 'core.admin.dashboard.quick.page', 'path' => '/admin/pages/new', 'permission' => 'core.pages.manage'],
            ['label_key' => 'core.admin.dashboard.quick.account', 'path' => '/admin/accounts/new', 'permission' => 'core.accounts.manage'],
            ['label_key' => 'core.admin.dashboard.quick.media', 'path' => '/admin/media', 'permission' => 'core.media.manage'],
            ['label_key' => 'core.admin.dashboard.quick.settings', 'path' => '/admin/settings', 'permission' => 'core.settings.manage'],
        ], fn (array $action) => $app->auth->can($action['permission'])));

        return $actions !== [] ? ['actions' => $actions] : [];
    }

    /**
     * System-Kennzahlen plus, mit core.update.manage, der Update-Status -
     * zusammengelegt, weil beides in derselben Kachel stand.
     *
     * @return array{health: array{version: string, cron_last: ?string}, update: ?array{count: int, names: list<string>, checked_at: ?string, enabled: bool}}
     */
    public static function systemHealth(App $app): array
    {
        $health = [
            'version' => $app->coreVersion(),
            'cron_last' => $app->db->query('SELECT MAX(last_finished_at) FROM task_run')->fetchColumn() ?: null,
        ];

        return ['health' => $health, 'update' => self::updateStatus($app)];
    }

    /** @return array{count: int, names: list<string>, checked_at: ?string, enabled: bool}|null null ohne core.update.manage */
    private static function updateStatus(App $app): ?array
    {
        if (!$app->site->isMain() || !$app->auth->can('core.update.manage')) {
            return null;
        }

        $enabled = ($app->config['update']['repo'] ?? '') !== '';
        $checks = new UpdateChecks($app);
        if ($enabled && $checks->isStale()) {
            // Best-effort and silent - same reasoning as before this moved here.
            $checks->refresh();
        }
        $available = $checks->available();

        return [
            'count' => count($available),
            'names' => array_map(fn (array $component) => ($component['kind'] === 'core' ? 'Modulento' : $component['id']) . ' ' . $component['latest'], $available),
            'checked_at' => $checks->checkedAt(),
            'enabled' => $enabled,
        ];
    }
}
