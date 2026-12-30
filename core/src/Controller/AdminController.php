<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Package\Packages;
use Modulento\Core\Support\Branding;
use Modulento\Core\Support\CoreDashboard;
use Modulento\Core\Support\Modules;
use Modulento\Core\Support\News;
use Modulento\Core\Support\Session;
use PDO;

final class AdminController extends Controller
{
    public function index(array $params): void
    {
        $app = $this->app;
        $news = new News($app);
        $news->refreshIfStale();

        $resolved = array_values(array_filter(array_map(
            fn (array $widget) => ['id' => $widget['id'], 'template' => $widget['template'], 'zone' => $widget['zone'], 'data' => ($widget['data'])($app)],
            $app->adminDashboard->visible()
        ), fn (array $widget) => $widget['data'] !== []));

        // As with the figures: the core's general charts step back once an
        // extension has one of its own to show.
        $charts = array_filter($resolved, fn (array $widget) => $widget['zone'] === 'charts');
        $ownCharts = array_filter($charts, fn (array $widget) => !str_starts_with($widget['id'], 'core.'));

        $this->render('@admin/index.twig', [
            // What waits for a decision is a safety alert, not a dashboard
            // preference: whoever hides the "Zu erledigen" tile gets this
            // banner instead.
            'action_queue' => in_array('core.action_queue', $app->adminDashboard->hiddenIds(), true) ? CoreDashboard::actionQueue($app) : [],
            // Like the banner above: hiding the news tile does not hide these.
            'security_news' => $news->security(),
            'figures' => $app->adminOverview->figures($app),
            'chart_widgets' => array_values($ownCharts !== [] ? $ownCharts : $charts),
            'main_widgets' => array_values(array_filter($resolved, fn (array $widget) => $widget['zone'] === 'main')),
            'side_widgets' => array_values(array_filter($resolved, fn (array $widget) => $widget['zone'] === 'side')),
            'setup_steps' => $this->setupSteps(),
        ]);
    }

    public function closeNews(array $params): void
    {
        (new News($this->app))->close((int) $this->app->auth->account()['id'], (string) ($_POST['id'] ?? ''));
        $this->redirect('/admin');
    }

    /** The show/hide + reorder settings for the dashboard's own tiles (/admin/dashboard-layout). */
    public function dashboardLayout(array $params): void
    {
        $app = $this->app;
        $hidden = $app->adminDashboard->hiddenIds();
        $zones = ['charts' => [], 'main' => [], 'side' => []];
        foreach ($app->adminDashboard->effectiveOrder() as $id) {
            $widget = $app->adminDashboard->all()[$id] ?? null;
            if ($widget !== null) {
                $zones[$widget['zone']][] = ['id' => $id, 'label_key' => $widget['label_key'], 'hidden' => in_array($id, $hidden, true)];
            }
        }

        $this->render('@admin/dashboard_layout.twig', ['zones' => $zones]);
    }

    public function saveDashboardVisibility(array $params): void
    {
        $visible = is_array($_POST['visible'] ?? null) ? array_filter($_POST['visible'], 'is_string') : [];
        $hidden = array_values(array_diff(array_keys($this->app->adminDashboard->all()), $visible));
        $this->app->adminDashboard->setHidden($hidden);
        Session::flash('success', $this->trans('core.admin.dashboard_layout.saved'));
        $this->redirect('/admin/dashboard-layout');
    }

    public function moveDashboardWidget(array $params): void
    {
        $direction = (string) ($_POST['direction'] ?? '');
        if (in_array($direction, ['up', 'down'], true)) {
            $this->app->adminDashboard->move((string) ($_POST['id'] ?? ''), $direction);
        }
        $this->redirect('/admin/dashboard-layout');
    }

    /**
     * A short, ordered first-run checklist (design, home page, pages, menu) -
     * shown only until every step the account may do is actually done, so
     * it guides a fresh install without lingering once the site is set up.
     *
     * @return list<array{label_key: string, path: string, done: bool}>
     */
    private function setupSteps(): array
    {
        $app = $this->app;
        $steps = array_values(array_filter([
            ['label_key' => 'core.admin.dashboard.setup.design', 'path' => '/admin/design', 'permission' => 'core.settings.manage', 'done' => $app->design->isCustomized()],
            ['label_key' => 'core.admin.dashboard.setup.home', 'path' => '/admin/home', 'permission' => 'core.settings.manage', 'done' => $app->homeLayout->isCustomized()],
            ['label_key' => 'core.admin.dashboard.setup.pages', 'path' => '/admin/pages', 'permission' => 'core.pages.manage', 'done' => $app->pages->all() !== []],
            ['label_key' => 'core.admin.dashboard.setup.menu', 'path' => '/admin/menu', 'permission' => 'core.settings.manage', 'done' => $app->customMenu->isCustomized()],
        ], fn (array $step) => $app->auth->can($step['permission'])));

        return array_filter($steps, fn (array $step) => !$step['done']) !== [] ? $steps : [];
    }

    public function modules(array $params): void
    {
        $modules = array_diff_key($this->app->modules->all(), array_flip($this->unlistedModules()));
        $this->render('@admin/modules.twig', ['modules' => array_map(
            fn (string $id, string $key) => ['id' => $id, 'key' => $key, 'enabled' => $this->app->modules->enabled($id)],
            array_keys($modules),
            $modules
        )]);
    }

    /** @return string[] */
    private function unlistedModules(): array
    {
        return $this->app->hasMarketplace() ? [] : Modules::MARKETPLACE;
    }

    public function saveModules(array $params): void
    {
        $chosen = is_array($_POST['modules'] ?? null) ? array_filter($_POST['modules'], 'is_string') : [];
        // What the form did not list stays as it was.
        $kept = array_filter($this->unlistedModules(), fn (string $id): bool => $this->app->modules->enabled($id));
        $chosen = array_merge(array_diff($chosen, $this->unlistedModules()), $kept);
        $this->app->modules->save(array_values(array_intersect(array_keys($this->app->modules->all()), $chosen)));
        Session::flash('success', $this->trans('core.admin.modules.saved'));
        $this->redirect('/admin/modules');
    }

    /**
     * One section of the menu as cards in coloured groups, with the key
     * figures that belong to it: where the section's own entry in the menu
     * leads. A section the account sees nothing of does not
     * exist for it.
     */
    public function section(array $params): void
    {
        $id = (string) $params['id'];
        $groups = $this->app->adminOverview->groups($this->app, $id);

        if ($groups === []) {
            http_response_code(404);
            $this->render('error.twig', ['status' => 404, 'message_key' => 'core.error.not_found']);
            return;
        }

        $this->render('@admin/section.twig', [
            'section' => ['id' => $id, 'label_key' => $this->app->adminMenuGroupLabels()[$id] ?? 'core.admin.group.' . $id],
            'figures' => $this->app->adminOverview->figures($this->app, $id),
            'card_groups' => $groups,
        ]);
    }

    /** How themes and extensions are built, for whoever administers the site. */
    public function docs(array $params): void
    {
        $this->render('@admin/docs.twig');
    }

    /** Every open-source library this installation runs on, read straight from Composer's own records so the list can never go stale. */
    public function credits(array $params): void
    {
        $file = $this->app->config['app']['root'] . '/vendor/composer/installed.json';
        $installed = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $packages = array_map(fn (array $package) => [
            'name' => $package['name'],
            'authors' => implode(', ', array_filter(array_map(fn (array $author) => $author['name'] ?? '', $package['authors'] ?? []))),
            'license' => implode(', ', $package['license'] ?? []),
            'homepage' => $package['homepage'] ?? ($package['source']['url'] ?? null),
        ], $installed['packages'] ?? []);
        usort($packages, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        // A theme that bundles its own font (self-hosted, no external request -
        // no scripts or fonts from a CDN) ships that font's license text
        // right alongside it, e.g. assets/fonts/OFL.txt (SIL Open Font License);
        // its first line is conventionally "Copyright <year> <font name> ...".
        $fontCredit = null;
        $licenseFile = $this->app->themes->activeFile('assets/fonts/OFL.txt');
        if ($licenseFile !== null) {
            $firstLine = trim((string) strtok((string) file_get_contents($licenseFile), "\n"));
            if (preg_match('/^Copyright\s+\d{4}\s+(.+)$/i', $firstLine, $match) === 1) {
                $fontCredit = ['name' => trim($match[1]), 'license' => 'SIL Open Font License 1.1'];
            }
        }

        $this->render('@admin/credits.twig', ['packages' => $packages, 'font_credit' => $fontCredit]);
    }

    public function tasks(array $params): void
    {
        $runs = $this->app->db
            ->query('SELECT name, last_started_at, last_finished_at, last_status, last_error FROM task_run')
            ->fetchAll(PDO::FETCH_UNIQUE);

        $tasks = [];
        foreach ($this->app->scheduler->taskNames() as $name) {
            $tasks[] = ['name' => $name] + ($runs[$name] ?? [
                'last_started_at' => null, 'last_finished_at' => null, 'last_status' => null, 'last_error' => null,
            ]);
        }

        $config = $this->app->config['app'];

        $this->render('@admin/tasks.twig', [
            'tasks' => $tasks,
            // The script is not executable by itself (an upload does not keep
            // that flag), it has to be handed to PHP. PHP_BINDIR is where
            // the PHP version serving this page keeps its command line
            // binary, which avoids an older default "php" on the host.
            'cron_command' => PHP_BINDIR . '/php ' . $config['root'] . '/bin/cron.php',
            'cron_url' => $config['cron_token'] !== '' ? $config['url'] . '/cron/' . $config['cron_token'] : null,
        ]);
    }

    public function themes(array $params): void
    {
        $removable = $this->app->site->isMain() && $this->app->auth->can('core.packages.manage');
        $this->render('@admin/themes.twig', [
            'themes' => array_map(
                fn (array $theme): array => $theme + ['removable' => $removable && !Packages::isShipped('theme', $theme['id'])],
                array_values($this->app->themes->siteThemes())
            ),
            'active' => $this->app->themes->active(),
            // Each kind's own file, without site_logo()'s fallback to the
            // light logo: here it matters whether one was uploaded for it.
            'branding' => array_combine(Branding::KINDS, array_map(
                fn (string $kind) => $this->app->branding->url($kind),
                Branding::KINDS
            )),
        ]);
    }

    public function activateTheme(array $params): void
    {
        $before = $this->app->themes->active();
        if ($this->app->themes->activate($params['id'])) {
            // Back to whichever home page the new theme brings (its own
            // home-layout.json, or the core's own default) - an operator
            // switching themes almost always wants the new theme's own
            // home page, not a leftover customization built for the
            // previous one. A page never actually hand-edited was already
            // showing the new theme's content on its own either way (see
            // HomeLayout::isCustomized()); this only matters once it was.
            if ($before !== $params['id']) {
                $this->app->homeLayout->reset();
                $this->app->drafts->discard('home');
            }
            Session::flash('success', $this->trans('core.admin.themes.activated', ['id' => $params['id']]));
        }

        $this->redirect('/admin/themes');
    }

    /** A logo or favicon of the site's own, in place of the default look. */
    public function saveBranding(array $params): void
    {
        $kind = (string) $params['kind'];
        if (!in_array($kind, Branding::KINDS, true)) {
            $this->redirect('/admin/themes');
            return;
        }

        $problem = $this->app->branding->set($kind, is_array($_FILES['file'] ?? null) ? $_FILES['file'] : []);
        Session::flash($problem === null ? 'success' : 'error', $this->trans($problem ?? 'core.admin.branding.saved', [
            'megabytes' => intdiv(Branding::MAX_BYTES, 1024 * 1024),
        ]));
        $this->redirect('/admin/themes');
    }

    public function deleteBranding(array $params): void
    {
        $kind = (string) $params['kind'];
        if (in_array($kind, Branding::KINDS, true)) {
            $this->app->branding->delete($kind);
            Session::flash('success', $this->trans('core.admin.branding.deleted'));
        }

        $this->redirect('/admin/themes');
    }
}
