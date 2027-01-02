<?php

declare(strict_types=1);

namespace Modulento\Core;

use Modulento\Core\Account\ApiTokens;
use Modulento\Core\Controller\AccountApiTokenController;
use Modulento\Core\Controller\AccountController;
use Modulento\Core\Controller\Api\AuthApiController;
use Modulento\Core\Controller\Api\MetaController;
use Modulento\Core\Controller\WebviewController;
use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Controller\AdminAccountController;
use Modulento\Core\Controller\AdminCatalogueController;
use Modulento\Core\Controller\AdminCustomFieldController;
use Modulento\Core\Controller\AdminController;
use Modulento\Core\Controller\AdminNoticeController;
use Modulento\Core\Controller\BackupController;
use Modulento\Core\Controller\AdminBadWordsController;
use Modulento\Core\Controller\AdminHomeController;
use Modulento\Core\Controller\AdminWidgetController;
use Modulento\Core\Controller\AdminMenuController;
use Modulento\Core\Controller\AdminOfferPageController;
use Modulento\Core\Controller\DesignController;
use Modulento\Core\Controller\AdminMediaController;
use Modulento\Core\Controller\AdminMessageController;
use Modulento\Core\Controller\AdminOrderController;
use Modulento\Core\Controller\AdminPaymentController;
use Modulento\Core\Controller\AdminProviderController;
use Modulento\Core\Controller\AdminSearchController;
use Modulento\Core\Controller\AdminRequestController;
use Modulento\Core\Controller\AssetController;
use Modulento\Core\Controller\AuthController;
use Modulento\Core\Controller\CronController;
use Modulento\Core\Controller\HomeController;
use Modulento\Core\Controller\InboxController;
use Modulento\Core\Controller\NotificationController;
use Modulento\Core\Controller\LayoutController;
use Modulento\Core\Controller\MediaController;
use Modulento\Core\Controller\OfferController;
use Modulento\Core\Controller\OrderController;
use Modulento\Core\Controller\DemoDataController;
use Modulento\Core\Controller\PackageController;
use Modulento\Core\Controller\ShopController;
use Modulento\Core\Controller\SupportController;
use Modulento\Core\Controller\PageController;
use Modulento\Core\Controller\PaymentController;
use Modulento\Core\Controller\PaymentSettingsController;
use Modulento\Core\Controller\HandbookController;
use Modulento\Core\Controller\ProviderController;
use Modulento\Core\Controller\RegistrationController;
use Modulento\Core\Controller\RequestController;
use Modulento\Core\Controller\AccountRatingController;
use Modulento\Core\Controller\ReviewController;
use Modulento\Core\Controller\SettingsController;
use Modulento\Core\Controller\TranslationController;
use Modulento\Core\Controller\UpdateController;
use Modulento\Core\Controller\ReportController;
use Modulento\Core\Controller\WithdrawalController;
use Modulento\Core\Controller\ExportController;
use Modulento\Core\Event\AccountLoggedIn;
use Modulento\Core\Site\Site;
use Modulento\Core\Site\SiteUnavailableException;
use Modulento\Core\Support\ClientIp;
use Modulento\Core\Support\CoreDashboard;
use Modulento\Core\Support\Database;
use Modulento\Core\Support\Migrator;
use Modulento\Core\Support\News;
use Modulento\Core\Support\RateLimiter;
use Modulento\Core\Support\SupportNotices;
use Modulento\Core\Support\RememberCookie;
use Modulento\Core\Support\Router;
use Modulento\Core\Support\Session;
use Modulento\Core\Support\Updater;

/**
 * The single bootstrap used by public/index.php, bin/cron.php and the other
 * CLI scripts, so web and command line always see the same routes, tasks
 * and extensions.
 */
final class Kernel
{
    /** The settings of one site; the main one unless another is named. */
    public static function config(string $root, ?Site $site = null): array
    {
        $site ??= Site::main($root);

        return require $root . '/config/config.php';
    }

    /** @throws NotConfiguredException|SiteUnavailableException */
    public static function boot(string $root, bool $web, ?Site $site = null): App
    {
        $site ??= Site::main($root);
        if ($site->locked) {
            throw new SiteUnavailableException("Site \"{$site->id}\" is locked");
        }

        $config = self::config($root, $site);

        if ($config['db']['name'] === '' || $config['db']['user'] === '') {
            // The setup page is for the main site only: on any other one
            // the first visitor could make the site their own.
            if (!$site->isMain()) {
                throw new SiteUnavailableException("Site \"{$site->id}\" has no database settings");
            }
            throw new NotConfiguredException('Database is not configured - copy .env.example to .env and fill in DB_*');
        }

        $db = Database::connect($config['db']);

        // New code is there for every site at once, its database changes
        // are not. Before any extension is loaded, and for administrators
        // too: code and tables that do not fit damage data. The main site
        // stays open, it is where the update is finished.
        if (!$site->isMain() && (Updater::isCopying($root) || Migrator::pending($db, $root) > 0)) {
            throw new SiteUnavailableException("Site \"{$site->id}\" waits for its database update");
        }

        $app = new App($config, $db);
        $app->translator->load($root . '/core/lang', 'core');

        // Core routes are registered first: the first match wins, so an
        // extension can never take over /login or /admin.
        self::registerCore($app);
        $app->extensions->loadEnabled($app);
        self::registerLast($app);
        self::loadThemeTexts($app);
        $app->translator->loadOverrides($site->langDir());

        if ($web) {
            $app->redirect = self::prepareRequest($app, $_SERVER['REQUEST_URI'] ?? '/');
        } else {
            $app->translator->setLocale($app->locales->default());
        }

        return $app;
    }

    /**
     * A site theme can bring texts of its own (a slogan, the steps on its
     * home page) in themes/<id>/lang/<locale>.php, with keys starting
     * "theme.". Only the active theme's are loaded.
     */
    public static function loadThemeTexts(App $app): void
    {
        foreach ($app->themes->siteDirs('lang') as $dir) {
            // siteDirs() lists the active theme first; "default" has no
            // texts of its own, and only one theme may define "theme.".
            $app->translator->load($dir, 'theme');
            break;
        }
    }

    /**
     * Reads the language from the address and starts the session.
     *
     * @return string|null an address to redirect to instead of answering
     *         (the default language requested with its prefix)
     */
    public static function prepareRequest(App $app, string $uri, bool $startSession = true): ?string
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $query = parse_url($uri, PHP_URL_QUERY);

        // Before REMOTE_ADDR changes: it says whether a proxy of ours asks.
        // From here on HTTPS is set exactly when the visitor uses it.
        if (ClientIp::isHttps($_SERVER, $app->config['app']['trusted_proxies'] ?? [])) {
            $_SERVER['HTTPS'] = 'on';
            if (!headers_sent()) {
                header('Strict-Transport-Security: max-age=31536000');
            }
        } else {
            unset($_SERVER['HTTPS']);
        }

        // From here on REMOTE_ADDR is the visitor, also behind a proxy.
        if (isset($_SERVER['REMOTE_ADDR'])) {
            $_SERVER['REMOTE_ADDR'] = ClientIp::resolve($_SERVER, $app->config['app']['trusted_proxies'] ?? []);
        }

        $app->translator->setFallback($app->locales->default());
        $app->translator->setSiteName($app->siteName());

        // Asset, cron and webhook requests need neither a login nor a
        // language, so they skip the session: no session file per cron call, and assets
        // load in parallel instead of queueing on the session lock.
        if (preg_match('#^/(assets|cron|media|webhooks)/#', $path) === 1) {
            $app->path = $path;
            $app->translator->setLocale($app->locales->default());
            return null;
        }

        if ($startSession) {
            Session::start($app->site->id);
        }

        // "Stay logged in": the session is gone (the browser was closed),
        // the cookie is still there. Only here, where a session exists to
        // log in to - never for the asset, cron and media requests above.
        if ($app->modules->enabled('remember_login') && RememberCookie::present() && !$app->auth->check()) {
            $accountId = $app->loginTokens->resume();
            if ($accountId !== null) {
                $app->auth->login($accountId);
                $app->events->dispatch(new AccountLoggedIn($accountId));
            }
        }

        $route = $app->locales->split($path);
        $app->path = $route['path'];
        $app->translator->setLocale($route['locale']);

        // The mobile API: an app sends its token instead of a session
        // cookie. Only below /api/ (with or without a language prefix), so
        // no page a browser asks for is ever touched by this.
        if (str_starts_with($app->path, '/api/') && !$app->auth->check()) {
            $token = ApiTokens::parseHeader($_SERVER['HTTP_AUTHORIZATION'] ?? null);
            $accountId = $token !== null ? $app->apiTokens->resolve($token['selector'], $token['secret']) : null;
            if ($accountId !== null) {
                $app->auth->login($accountId);
                // The login lasts for this request only: the session's
                // cookie is not sent and the session ends with the answer.
                // Otherwise a client that keeps cookies would stay logged
                // in after its token was revoked.
                header_remove('Set-Cookie');
                register_shutdown_function(static function (): void {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_destroy();
                    }
                });
            }
        }

        return $route['redirect'] !== null ? $route['redirect'] . ($query ? '?' . $query : '') : null;
    }

    /** Public so the test suite checks the real route table. */
    public static function registerCore(App $app): void
    {
        $router = $app->router;

        $router->get('/', [HomeController::class, 'index'], Router::PUBLIC);

        $router->get('/assets/theme/{path*}', [AssetController::class, 'theme'], Router::PUBLIC);
        $router->get('/assets/admin/{path*}', [AssetController::class, 'admin'], Router::PUBLIC);
        $router->get('/assets/ext/{id}/{path*}', [AssetController::class, 'extension'], Router::PUBLIC);
        $router->get('/media/offers/{id}/{file}', [MediaController::class, 'offerImage'], Router::PUBLIC);
        $router->get('/cron/{token}', [CronController::class, 'run'], Router::PUBLIC);

        $router->get('/login', [AuthController::class, 'showLogin'], Router::PUBLIC);
        $router->post('/login', [AuthController::class, 'login'], Router::PUBLIC);
        $router->post('/logout', [AuthController::class, 'logout']);
        $router->get('/login/google', [AuthController::class, 'googleStart'], Router::PUBLIC);
        $router->get('/login/google/callback', [AuthController::class, 'googleCallback'], Router::PUBLIC);

        $router->get('/register', [RegistrationController::class, 'showRegister'], Router::PUBLIC);
        $router->post('/register', [RegistrationController::class, 'register'], Router::PUBLIC);
        $router->get('/verify-email/{token}', [AuthController::class, 'showVerifyEmail'], Router::PUBLIC);
        $router->post('/verify-email/resend', [AuthController::class, 'resendVerification'], Router::PUBLIC);
        $router->post('/verify-email/{token}', [AuthController::class, 'verifyEmail'], Router::PUBLIC);
        $router->get('/forgot-password', [RegistrationController::class, 'showForgot'], Router::PUBLIC);
        $router->post('/forgot-password', [RegistrationController::class, 'forgot'], Router::PUBLIC);
        $router->get('/reset-password/{token}', [RegistrationController::class, 'showReset'], Router::PUBLIC);
        $router->post('/reset-password/{token}', [RegistrationController::class, 'reset'], Router::PUBLIC);

        $router->get('/account', [AccountController::class, 'dashboard']);
        $router->get('/account/settings', [AccountController::class, 'index']);
        $router->post('/account/stop-impersonating', [AccountController::class, 'stopImpersonating']);
        $router->post('/account/profile', [AccountController::class, 'updateProfile']);
        $router->post('/account/appearance', [AccountController::class, 'updateAppearance']);
        $router->post('/account/admin-layout', [AccountController::class, 'updateAdminLayout'], 'core.admin.access');
        $router->post('/account/password', [AccountController::class, 'changePassword']);
        $router->post('/account/email', [AccountController::class, 'changeEmail']);
        $router->get('/account/confirm-email/{token}', [AccountController::class, 'confirmEmail']);
        $router->get('/account/export', [AccountController::class, 'export']);
        $router->post('/account/delete', [AccountController::class, 'delete']);
        $router->get('/account/provider', [ProviderController::class, 'edit']);
        $router->post('/account/provider', [ProviderController::class, 'save']);
        $router->post('/account/billing', [AccountController::class, 'updateBilling']);

        // The mobile API (v1): JSON, authenticated by a Bearer token (see
        // prepareRequest()). No form of this site posts here, so there is
        // no session-bound CSRF token an app could send.
        $router->post('/api/v1/auth/login', [AuthApiController::class, 'login'], Router::PUBLIC, csrfExempt: true);
        $router->post('/api/v1/auth/logout', [AuthApiController::class, 'logout'], Router::AUTH, csrfExempt: true);
        $router->post('/api/v1/auth/webview-handoff', [AuthApiController::class, 'webviewHandoff'], Router::AUTH, csrfExempt: true);
        $router->get('/api/v1/meta', [MetaController::class, 'index']);
        $router->get('/webview/session', [WebviewController::class, 'session'], Router::PUBLIC);
        $router->get('/account/api-tokens', [AccountApiTokenController::class, 'index']);
        $router->post('/account/api-tokens/{id}/revoke', [AccountApiTokenController::class, 'revoke']);

        $router->get('/account/payments', [PaymentSettingsController::class, 'index']);
        $router->post('/account/payments/transfer', [PaymentSettingsController::class, 'saveTransfer']);
        $router->post('/account/payments/paypal', [PaymentSettingsController::class, 'savePaypal']);
        $router->post('/account/payments/paypal/check', [PaymentSettingsController::class, 'checkPaypal']);
        $router->post('/account/payments/stripe/connect', [PaymentSettingsController::class, 'connectStripe']);
        // Stripe sends the provider back to these two with a plain link.
        $router->get('/account/payments/stripe/return', [PaymentSettingsController::class, 'stripeStatus']);
        $router->get('/account/payments/stripe/refresh', [PaymentSettingsController::class, 'resumeStripe']);
        $router->post('/account/payments/stripe/status', [PaymentSettingsController::class, 'stripeStatus']);
        $router->post('/account/payments/{method}/delete', [PaymentSettingsController::class, 'delete']);

        $router->get('/account/offers', [OfferController::class, 'mine']);
        $router->get('/account/offers/new', [OfferController::class, 'create']);
        $router->post('/account/offers/new', [OfferController::class, 'save']);
        // Before the routes with {id}, which would take "wizard" for an offer.
        $router->post('/account/offers/wizard', [OfferController::class, 'wizard']);
        $router->get('/account/offers/{id}', [OfferController::class, 'edit']);
        $router->post('/account/offers/{id}', [OfferController::class, 'save']);
        $router->post('/account/offers/{id}/submit', [OfferController::class, 'submit']);
        $router->post('/account/offers/{id}/pause', [OfferController::class, 'pause']);
        $router->post('/account/offers/{id}/resume', [OfferController::class, 'resume']);
        $router->post('/account/offers/{id}/delete', [OfferController::class, 'delete']);
        $router->post('/account/offers/{id}/images', [OfferController::class, 'uploadImage']);
        $router->post('/account/offers/{id}/images/{image}/delete', [OfferController::class, 'deleteImage']);

        $router->get('/offers', [OfferController::class, 'index'], Router::PUBLIC);
        $router->get('/offers/{slug}', [OfferController::class, 'show'], Router::PUBLIC);
        $router->get('/offers/{slug}/order', [OrderController::class, 'form']);
        $router->post('/offers/{slug}/order', [OrderController::class, 'place']);

        $router->get('/account/orders', [OrderController::class, 'purchases']);
        $router->get('/account/sales', [OrderController::class, 'sales']);
        $router->get('/orders/{id}', [OrderController::class, 'show']);
        $router->post('/orders/{id}/transition', [OrderController::class, 'transition']);
        $router->post('/orders/{id}/message', [OrderController::class, 'message']);
        $router->post('/orders/{id}/paid', [OrderController::class, 'markPaid']);
        $router->post('/orders/{id}/pay', [PaymentController::class, 'pay']);
        $router->post('/orders/{id}/payment-method', [PaymentController::class, 'choose']);
        $router->get('/orders/{id}/payments/{payment}/return', [PaymentController::class, 'back']);
        // Called by Stripe, not by a browser: no session, no CSRF token.
        // The signature of the request is what authenticates it.
        $router->post('/webhooks/stripe', [PaymentController::class, 'stripeWebhook'], Router::PUBLIC, csrfExempt: true);
        $router->get('/orders/{id}/files/{file}', [OrderController::class, 'download']);
        $router->get('/categories/{slug}', [OfferController::class, 'category'], Router::PUBLIC);


        $router->get('/providers', [ProviderController::class, 'index'], Router::PUBLIC);
        $router->get('/providers/{slug}', [ProviderController::class, 'show'], Router::PUBLIC);

        // The operator's manual: public, so it is there before anyone has an account.
        $router->get('/handbook', [HandbookController::class, 'index'], Router::PUBLIC);
        $router->get('/handbook/{slug}', [HandbookController::class, 'chapter'], Router::PUBLIC);

        $router->get('/admin', [AdminController::class, 'index'], 'core.admin.access');
        $router->get('/admin/docs', [AdminController::class, 'docs'], 'core.admin.access');
        $router->get('/admin/credits', [AdminController::class, 'credits'], 'core.admin.access');
        $router->get('/admin/search', [AdminSearchController::class, 'index'], 'core.admin.access');
        $router->get('/admin/section/{id}', [AdminController::class, 'section'], 'core.admin.access');
        $router->get('/admin/notices', [AdminNoticeController::class, 'index'], 'core.admin.access');
        $router->get('/admin/notices/preview', [AdminNoticeController::class, 'preview'], 'core.admin.access');
        $router->get('/admin/notices/count', [AdminNoticeController::class, 'count'], 'core.admin.access');

        // Optional functions (Administration → Modules). A module that is
        // switched off has no routes and no menu entries; its data stays.
        $modules = $app->modules;
        $router->get('/admin/modules', [AdminController::class, 'modules'], 'core.settings.manage');
        $router->post('/admin/modules', [AdminController::class, 'saveModules'], 'core.settings.manage');

        // Show/hide + reorder settings for the admin dashboard's own tiles
        // (both the core's own, registered right below, and every
        // extension's via Registrar::adminDashboardSection()).
        $router->get('/admin/dashboard-layout', [AdminController::class, 'dashboardLayout'], 'core.settings.manage');
        $router->post('/admin/dashboard-layout', [AdminController::class, 'saveDashboardVisibility'], 'core.settings.manage');
        $router->post('/admin/dashboard-layout/move', [AdminController::class, 'moveDashboardWidget'], 'core.settings.manage');

        $app->adminDashboard->register('core.action_queue', 'core.admin.dashboard.queue', '@admin/dashboard/action_queue.twig', fn (App $app) => CoreDashboard::actionQueueTile($app), 'main');
        $app->adminDashboard->register('core.recent_orders', 'core.admin.dashboard.recent_orders', '@admin/dashboard/recent_orders.twig', fn (App $app) => CoreDashboard::recentOrders($app), 'main');
        $app->adminDashboard->register('core.news', 'core.admin.news.title', '@admin/dashboard/news.twig', fn (App $app) => (new News($app))->tile(), 'side');
        $app->adminDashboard->register('core.quick_actions', 'core.admin.dashboard.quick_actions', '@admin/dashboard/quick_actions.twig', fn (App $app) => CoreDashboard::quickActions($app), 'side');
        $app->adminDashboard->register('core.system_health', 'core.admin.dashboard.health', '@admin/dashboard/system_health.twig', fn (App $app) => CoreDashboard::systemHealth($app), 'side');
        $app->adminDashboard->register('core.chart_accounts', 'core.admin.dashboard.chart.accounts', '@admin/dashboard/chart.twig', fn (App $app) => CoreDashboard::accountsChart($app), 'charts');
        $app->adminDashboard->register('core.chart_orders', 'core.admin.dashboard.chart.orders', '@admin/dashboard/chart.twig', fn (App $app) => CoreDashboard::ordersChart($app), 'charts');
        CoreDashboard::registerOverview($app);
        $router->get('/media/branding/{file}', [MediaController::class, 'branding'], Router::PUBLIC);
        $router->get('/media/library/{file}', [MediaController::class, 'library'], Router::PUBLIC);
        $router->get('/design/text/{file}', [DesignController::class, 'textColours'], Router::PUBLIC);
        $router->get('/design/{file}', [DesignController::class, 'stylesheet'], Router::PUBLIC);
        if ($modules->enabled('avatars')) {
            $router->get('/media/avatars/{file}', [MediaController::class, 'avatar'], Router::PUBLIC);
            $router->post('/account/avatar', [AccountController::class, 'setAvatar']);
            $router->post('/account/avatar/delete', [AccountController::class, 'deleteAvatar']);
        }
        if ($modules->enabled('identity')) {
            $router->post('/account/identity', [AccountController::class, 'submitIdentity']);
        }
        if ($modules->enabled('remember_login')) {
            $router->post('/account/sessions/revoke', [AccountController::class, 'revokeSessions']);
        }
        // The Postfach overview and its unread count - switched off, the
        // messages themselves (on their order or offer page) are unaffected.
        if ($modules->enabled('inbox')) {
            $router->get('/account/messages', [InboxController::class, 'index']);
            $router->get('/account/messages/preview', [InboxController::class, 'preview']);
            $router->get('/account/unread', [AccountController::class, 'unread']);
        }
        // The bell: an overview of what happened, written at the points
        // that already tell the account something by e-mail - see
        // Notification\Notifications. Switched off writes nothing either
        // (the check lives in the service, not at each call site).
        if ($modules->enabled('notifications')) {
            $router->get('/account/notifications', [NotificationController::class, 'index']);
            $router->get('/account/notifications/preview', [NotificationController::class, 'preview']);
            $router->get('/account/notifications/unread', [NotificationController::class, 'unread']);
        }
        // Requests: a buyer describes what they need, providers apply, one
        // gets accepted and becomes a real order (Request\RequestFlow).
        if ($modules->enabled('requests')) {
            $router->get('/requests', [RequestController::class, 'index'], Router::PUBLIC);
            $router->get('/requests/{slug}', [RequestController::class, 'show'], Router::PUBLIC);
            $router->post('/requests/{slug}/apply', [RequestController::class, 'apply']);
            $router->get('/account/requests', [RequestController::class, 'mine']);
            $router->get('/account/requests/new', [RequestController::class, 'create']);
            $router->post('/account/requests/new', [RequestController::class, 'save']);
            $router->get('/account/requests/{id}/edit', [RequestController::class, 'edit']);
            $router->post('/account/requests/{id}', [RequestController::class, 'save']);
            $router->post('/account/requests/{id}/delete', [RequestController::class, 'delete']);
            $router->get('/account/requests/{id}/applications', [RequestController::class, 'applications']);
            $router->get('/account/requests/{id}/applications/{appId}/accept', [RequestController::class, 'confirmAccept']);
            $router->post('/account/requests/{id}/applications/{appId}/accept', [RequestController::class, 'accept']);
            $router->get('/account/applications', [RequestController::class, 'myApplications']);
            $router->post('/account/applications/{id}/withdraw', [RequestController::class, 'withdraw']);
            $router->get('/admin/requests', [AdminRequestController::class, 'index'], 'core.requests.manage');
            $router->get('/admin/requests/{id}', [AdminRequestController::class, 'request'], 'core.requests.manage');
            $router->post('/admin/requests/{id}/decide', [AdminRequestController::class, 'decide'], 'core.requests.manage');
        }
        if ($modules->enabled('contact')) {
            $router->post('/offers/{slug}/contact', [OfferController::class, 'contact']);
            $router->post('/offers/{slug}/contact/{asker}', [OfferController::class, 'reply']);
        }
        if ($modules->enabled('reviews')) {
            $router->post('/orders/{id}/review', [ReviewController::class, 'create']);
            $router->post('/orders/{id}/review/reply', [ReviewController::class, 'reply']);
            $router->get('/admin/reviews', [ReviewController::class, 'index'], 'core.reviews.manage');
            $router->post('/admin/reviews/{id}/hide', [ReviewController::class, 'hide'], 'core.reviews.manage');
            $router->post('/admin/reviews/{id}/show', [ReviewController::class, 'show'], 'core.reviews.manage');
        
            // Rating an account directly, not one order - see AccountRatings::canRate().
            $router->get('/account/ratings', [AccountRatingController::class, 'mine']);
            $router->post('/accounts/{id}/rating', [AccountRatingController::class, 'create']);
            $router->post('/account-ratings/{id}/reply', [AccountRatingController::class, 'reply']);
            $router->get('/admin/account-ratings', [AccountRatingController::class, 'index'], 'core.reviews.manage');
            $router->post('/admin/account-ratings/{id}/hide', [AccountRatingController::class, 'hide'], 'core.reviews.manage');
            $router->post('/admin/account-ratings/{id}/show', [AccountRatingController::class, 'show'], 'core.reviews.manage');
        }
        if ($modules->enabled('withdrawal')) {
            // The withdrawal form is public on purpose: it has to be reachable
            // for the whole withdrawal period, also by someone who cannot log in.
            $router->get('/withdrawal', [WithdrawalController::class, 'form'], Router::PUBLIC);
            $router->post('/withdrawal', [WithdrawalController::class, 'review'], Router::PUBLIC);
            $router->post('/withdrawal/confirm', [WithdrawalController::class, 'confirm'], Router::PUBLIC);
            $router->get('/withdrawal/done', [WithdrawalController::class, 'done'], Router::PUBLIC);
            $router->get('/admin/withdrawals', [WithdrawalController::class, 'index'], 'core.orders.manage');
            $router->post('/admin/withdrawals/{id}/handled', [WithdrawalController::class, 'handled'], 'core.orders.manage');
        }
        if ($modules->enabled('reports')) {
            // Reporting content needs no account: whoever sees something
            // illegal has to be able to say so.
            $router->get('/report', [ReportController::class, 'form'], Router::PUBLIC);
            $router->post('/report', [ReportController::class, 'send'], Router::PUBLIC);
            $router->get('/report/done', [ReportController::class, 'done'], Router::PUBLIC);
            $router->get('/admin/reports', [ReportController::class, 'index'], 'core.reports.manage');
            $router->post('/admin/reports/{id}/decide', [ReportController::class, 'decide'], 'core.reports.manage');
        }
        $router->get('/admin/extensions', [PackageController::class, 'index'], 'core.packages.manage');
        // The former separate "Pakete" page - kept reachable for old
        // bookmarks/menus, folded into the one page above.
        $router->get('/admin/packages', fn () => header('Location: ' . $app->url('/admin/extensions')), 'core.packages.manage');
        $router->get('/admin/tasks', [AdminController::class, 'tasks'], 'core.tasks.view');

        $router->get('/admin/settings', [SettingsController::class, 'index'], 'core.settings.manage');
        $router->post('/admin/settings', [SettingsController::class, 'save'], 'core.settings.manage');
        $router->post('/admin/settings/test-mail', [SettingsController::class, 'testMail'], 'core.settings.manage');
        $router->get('/admin/translations', [TranslationController::class, 'index'], 'core.settings.manage');
        $router->post('/admin/translations', [TranslationController::class, 'save'], 'core.settings.manage');
        $router->post('/admin/translations/reset', [TranslationController::class, 'reset'], 'core.settings.manage');
        $router->get('/admin/payments', [AdminPaymentController::class, 'index'], 'core.settings.manage');
        $router->post('/admin/payments', [AdminPaymentController::class, 'save'], 'core.settings.manage');

        $router->get('/admin/design', [DesignController::class, 'index'], 'core.settings.manage');
        $router->post('/admin/design', [DesignController::class, 'save'], 'core.settings.manage');
        $router->post('/admin/design/reset', [DesignController::class, 'reset'], 'core.settings.manage');
        $router->get('/admin/offer-page', [AdminOfferPageController::class, 'index'], 'core.settings.manage');
        $router->post('/admin/offer-page', [AdminOfferPageController::class, 'save'], 'core.settings.manage');
        // The blocks of the home page and of a content page: the same requests, see LayoutController.
        LayoutController::routes($router, '/admin/home', 'core.settings.manage');
        LayoutController::routes($router, '/admin/pages/{id}/blocks', 'core.pages.manage');
        $router->post('/admin/offer-page/order', [AdminOfferPageController::class, 'order'], 'core.settings.manage');
        $router->post('/admin/offer-page/field', [AdminOfferPageController::class, 'field'], 'core.settings.manage');
        $router->post('/admin/offer-page/add', [AdminOfferPageController::class, 'add'], 'core.settings.manage');
        $router->post('/admin/offer-page/delete', [AdminOfferPageController::class, 'delete'], 'core.settings.manage');
        $router->get('/admin/home', [AdminHomeController::class, 'index'], 'core.settings.manage');
        $router->get('/admin/widgets', [AdminWidgetController::class, 'index'], 'core.settings.manage');
        $router->get('/admin/widgets/new', [AdminWidgetController::class, 'create'], 'core.settings.manage');
        $router->post('/admin/widgets/new', [AdminWidgetController::class, 'save'], 'core.settings.manage');
        $router->post('/admin/widgets/{id}/delete', [AdminWidgetController::class, 'delete'], 'core.settings.manage');
        $router->get('/admin/menu', [AdminMenuController::class, 'index'], 'core.settings.manage');
        $router->post('/admin/menu', [AdminMenuController::class, 'save'], 'core.settings.manage');
        $router->post('/admin/menu/reorder', [AdminMenuController::class, 'reorder'], 'core.settings.manage');
        $router->get('/admin/badwords', [AdminBadWordsController::class, 'index'], 'core.settings.manage');
        $router->post('/admin/badwords', [AdminBadWordsController::class, 'save'], 'core.settings.manage');
        $router->post('/admin/badwords/reset', [AdminBadWordsController::class, 'reset'], 'core.settings.manage');
        $router->get('/admin/media', [AdminMediaController::class, 'index'], 'core.media.manage');
        $router->post('/admin/media', [AdminMediaController::class, 'upload'], 'core.media.manage');
        $router->post('/admin/media/pick', [AdminMediaController::class, 'pick'], 'core.media.manage');
        $router->post('/admin/media/{id}/delete', [AdminMediaController::class, 'delete'], 'core.media.manage');
        $router->get('/admin/pages', [PageController::class, 'index'], 'core.pages.manage');
        $router->get('/admin/pages/new', [PageController::class, 'edit'], 'core.pages.manage');
        $router->post('/admin/pages/{id}/field', [LayoutController::class, 'title'], 'core.pages.manage');
        $router->post('/admin/pages/new', [PageController::class, 'save'], 'core.pages.manage');
        $router->get('/admin/pages/{id}', [PageController::class, 'edit'], 'core.pages.manage');
        $router->post('/admin/pages/{id}', [PageController::class, 'save'], 'core.pages.manage');
        $router->post('/admin/pages/{id}/delete', [PageController::class, 'delete'], 'core.pages.manage');

        $router->get('/admin/orders', [AdminOrderController::class, 'index'], 'core.orders.manage');
        $router->get('/admin/orders/{id}', [AdminOrderController::class, 'show'], 'core.orders.manage');
        $router->post('/admin/orders/{id}/transition', [AdminOrderController::class, 'transition'], 'core.orders.manage');
        $router->get('/admin/orders/{id}/files/{file}', [AdminOrderController::class, 'download'], 'core.orders.manage');

        // Every message on the platform - order messages and offer
        // questions, each in their own tab; see AdminMessageController.
        $router->get('/admin/messages', [AdminMessageController::class, 'index'], 'core.messages.manage');
        $router->post('/admin/messages/{kind}/{id}/hide', [AdminMessageController::class, 'hide'], 'core.messages.manage');
        $router->post('/admin/messages/{kind}/{id}/show', [AdminMessageController::class, 'show'], 'core.messages.manage');
        $router->post('/admin/messages/{kind}/{id}/dismiss', [AdminMessageController::class, 'dismiss'], 'core.messages.manage');




        $router->get('/admin/offers', [AdminCatalogueController::class, 'offers'], 'core.offers.manage');
        $router->get('/admin/offers/{id}', [AdminCatalogueController::class, 'offer'], 'core.offers.manage');
        $router->post('/admin/offers/{id}/decide', [AdminCatalogueController::class, 'decide'], 'core.offers.manage');

        $router->get('/admin/categories', [AdminCatalogueController::class, 'categories'], 'core.categories.manage');
        $router->post('/admin/categories/import', [AdminCatalogueController::class, 'importCategories'], 'core.categories.manage');
        $router->get('/admin/categories/import/template', [AdminCatalogueController::class, 'categoryImportTemplate'], 'core.categories.manage');
        $router->get('/admin/categories/new', [AdminCatalogueController::class, 'editCategory'], 'core.categories.manage');
        $router->post('/admin/categories/new', [AdminCatalogueController::class, 'saveCategory'], 'core.categories.manage');
        $router->get('/admin/categories/{id}', [AdminCatalogueController::class, 'editCategory'], 'core.categories.manage');
        $router->post('/admin/categories/{id}', [AdminCatalogueController::class, 'saveCategory'], 'core.categories.manage');
        $router->post('/admin/categories/{id}/delete', [AdminCatalogueController::class, 'deleteCategory'], 'core.categories.manage');

        $router->get('/admin/custom-fields', [AdminCustomFieldController::class, 'index'], 'core.custom_fields.manage');
        $router->get('/admin/custom-fields/new', [AdminCustomFieldController::class, 'edit'], 'core.custom_fields.manage');
        $router->post('/admin/custom-fields/new', [AdminCustomFieldController::class, 'save'], 'core.custom_fields.manage');
        $router->get('/admin/custom-fields/{id}', [AdminCustomFieldController::class, 'edit'], 'core.custom_fields.manage');
        $router->post('/admin/custom-fields/{id}', [AdminCustomFieldController::class, 'save'], 'core.custom_fields.manage');
        $router->post('/admin/custom-fields/{id}/delete', [AdminCustomFieldController::class, 'delete'], 'core.custom_fields.manage');

        $router->get('/admin/providers', [AdminProviderController::class, 'index'], 'core.providers.manage');
        $router->get('/admin/providers/{id}', [AdminProviderController::class, 'show'], 'core.providers.manage');
        $router->post('/admin/providers/{id}/decide', [AdminProviderController::class, 'decide'], 'core.providers.manage');

        $router->get('/admin/accounts', [AdminAccountController::class, 'index'], 'core.accounts.manage');
        $router->get('/admin/accounts/new', [AdminAccountController::class, 'createForm'], 'core.accounts.manage');
        $router->post('/admin/accounts/new', [AdminAccountController::class, 'create'], 'core.accounts.manage');
        $router->post('/admin/accounts/{id}/impersonate', [AdminAccountController::class, 'impersonate'], 'core.accounts.impersonate');
        $router->get('/admin/accounts/{id}', [AdminAccountController::class, 'show'], 'core.accounts.manage');
        $router->post('/admin/accounts/{id}/block', [AdminAccountController::class, 'block'], 'core.accounts.manage');
        $router->post('/admin/accounts/{id}/unblock', [AdminAccountController::class, 'unblock'], 'core.accounts.manage');
        $router->post('/admin/accounts/{id}/demo-mode/enable', [AdminAccountController::class, 'enableDemoMode'], 'core.accounts.manage');
        $router->post('/admin/accounts/{id}/demo-mode/disable', [AdminAccountController::class, 'disableDemoMode'], 'core.accounts.manage');
        $router->post('/admin/accounts/{id}/verify', [AdminAccountController::class, 'verify'], 'core.accounts.manage');
        // Without the module too: documents handed in before stay readable for whoever is responsible for them.
        $router->get('/admin/accounts/{id}/identity/files/{file}', [AdminAccountController::class, 'identityFile'], 'core.accounts.manage');
        if ($app->modules->enabled('identity')) {
            $router->post('/admin/accounts/{id}/identity/decide', [AdminAccountController::class, 'decideIdentity'], 'core.accounts.manage');
        }
        $router->post('/admin/accounts/{id}/reset', [AdminAccountController::class, 'sendReset'], 'core.accounts.manage');
        $router->post('/admin/accounts/{id}/delete', [AdminAccountController::class, 'delete'], 'core.accounts.manage');
        $router->post('/admin/accounts/{id}/roles', [AdminAccountController::class, 'setRoles'], 'core.roles.manage');

        $router->get('/admin/roles', [AdminAccountController::class, 'roles'], 'core.roles.manage');
        $router->get('/admin/roles/new', [AdminAccountController::class, 'editRole'], 'core.roles.manage');
        $router->post('/admin/roles/new', [AdminAccountController::class, 'saveRole'], 'core.roles.manage');
        $router->get('/admin/roles/{id}', [AdminAccountController::class, 'editRole'], 'core.roles.manage');
        $router->post('/admin/roles/{id}', [AdminAccountController::class, 'saveRole'], 'core.roles.manage');
        $router->post('/admin/roles/{id}/delete', [AdminAccountController::class, 'deleteRole'], 'core.roles.manage');

        $router->get('/admin/themes', [AdminController::class, 'themes'], 'core.themes.manage');
        $router->post('/admin/themes/{id}/activate', [AdminController::class, 'activateTheme'], 'core.themes.manage');
        $router->post('/admin/branding/{kind}', [AdminController::class, 'saveBranding'], 'core.themes.manage');
        $router->post('/admin/branding/{kind}/delete', [AdminController::class, 'deleteBranding'], 'core.themes.manage');

        $router->post('/admin/packages/install', [PackageController::class, 'install'], 'core.packages.manage');
        $router->post('/admin/packages/upload', [PackageController::class, 'upload'], 'core.packages.manage');
        $router->post('/admin/packages/{kind}/{id}/update', [PackageController::class, 'update'], 'core.packages.manage');
        $router->post('/admin/packages/{kind}/{id}/remove', [PackageController::class, 'remove'], 'core.packages.manage');
        $router->post('/admin/packages/{kind}/{id}/enable', [PackageController::class, 'enable'], 'core.packages.manage');
        $router->post('/admin/packages/{kind}/{id}/disable', [PackageController::class, 'disable'], 'core.packages.manage');
        $router->post('/admin/licenses', [PackageController::class, 'saveLicense'], 'core.packages.manage');
        $router->post('/admin/licenses/{product}/remove', [PackageController::class, 'removeLicense'], 'core.packages.manage');
        $router->post('/admin/licenses/{product}/billing-portal', [PackageController::class, 'requestBillingPortal'], 'core.packages.manage');

        $router->get('/admin/shop', [ShopController::class, 'index'], 'core.packages.manage');
        $router->post('/admin/shop/{product}/buy', [ShopController::class, 'buy'], 'core.packages.manage');
        $router->post('/admin/shop/{product}/install', [ShopController::class, 'install'], 'core.packages.manage');
        $router->post('/admin/shop/master', [ShopController::class, 'saveMasterLicense'], 'core.packages.manage');
        $router->post('/admin/shop/master/remove', [ShopController::class, 'removeMasterLicense'], 'core.packages.manage');

        $router->get('/admin/support', [SupportController::class, 'index'], 'core.packages.manage');
        $router->post('/admin/support', [SupportController::class, 'create'], 'core.packages.manage');
        $router->get('/admin/support/{reference}', [SupportController::class, 'show'], 'core.packages.manage');
        $router->post('/admin/support/{reference}/reply', [SupportController::class, 'reply'], 'core.packages.manage');
        $router->get('/admin/support/attachments/{message_id}', [SupportController::class, 'attachment'], 'core.packages.manage');

        $router->get('/admin/demo-data', [DemoDataController::class, 'index'], 'core.demo_data.manage');
        $router->post('/admin/demo-data/generate', [DemoDataController::class, 'generate'], 'core.demo_data.manage');
        $router->post('/admin/demo-data/clear', [DemoDataController::class, 'clear'], 'core.demo_data.manage');

        $router->post('/admin/news/close', [AdminController::class, 'closeNews'], 'core.update.manage');

        $router->get('/admin/updates', [UpdateController::class, 'index'], 'core.update.manage');
        $router->post('/admin/updates/sites/{id}', [UpdateController::class, 'migrateSite'], 'core.update.manage');
        $router->post('/admin/updates/migrate', [UpdateController::class, 'migrate'], 'core.update.manage');
        $router->post('/admin/updates/clear-cache', [UpdateController::class, 'clearCache'], 'core.update.manage');
        $router->post('/admin/updates/check', [UpdateController::class, 'check'], 'core.update.manage');
        $router->post('/admin/updates/apply', [UpdateController::class, 'apply'], 'core.update.manage');
        $router->post('/admin/updates/apply-all', [UpdateController::class, 'applyAll'], 'core.update.manage');

        $router->get('/admin/backup', [BackupController::class, 'index'], 'core.backup.manage');
        $router->post('/admin/backup/create', [BackupController::class, 'create'], 'core.backup.manage');
        $router->get('/admin/backup/{name}/download', [BackupController::class, 'download'], 'core.backup.manage');
        $router->post('/admin/backup/{name}/delete', [BackupController::class, 'delete'], 'core.backup.manage');

        $router->get('/admin/export', [ExportController::class, 'index'], 'core.settings.manage');
        $router->post('/admin/export', [ExportController::class, 'export'], 'core.settings.manage');
        $router->post('/admin/import', [ExportController::class, 'import'], 'core.settings.manage');

        $app->addPermission('core.admin.access', 'core.permission.admin_access');
        $app->addPermission('core.tasks.view', 'core.permission.tasks_view');
        $app->addPermission('core.themes.manage', 'core.permission.themes_manage');
        $app->addPermission('core.settings.manage', 'core.permission.settings_manage');
        $app->addPermission('core.pages.manage', 'core.permission.pages_manage');
        $app->addPermission('core.media.manage', 'core.permission.media_manage');
        $app->addPermission('core.orders.manage', 'core.permission.orders_manage');
        $app->addPermission('core.messages.manage', 'core.permission.messages_manage');
        if ($app->modules->enabled('reviews')) {
            $app->addPermission('core.reviews.manage', 'core.permission.reviews_manage');
        }
        if ($app->modules->enabled('reports')) {
            $app->addPermission('core.reports.manage', 'core.permission.reports_manage');
        }
        $app->addPermission('core.offers.manage', 'core.permission.offers_manage');
        $app->addPermission('core.requests.manage', 'core.permission.requests_manage');
        $app->addPermission('core.categories.manage', 'core.permission.categories_manage');
        $app->addPermission('core.custom_fields.manage', 'core.permission.custom_fields_manage');
        $app->addPermission('core.providers.manage', 'core.permission.providers_manage');
        $app->addPermission('core.accounts.manage', 'core.permission.accounts_manage');
        $app->addPermission('core.accounts.impersonate', 'core.permission.accounts_impersonate');
        $app->addPermission('core.roles.manage', 'core.permission.roles_manage');
        $app->addPermission('core.update.manage', 'core.permission.update_manage');
        $app->addPermission('core.backup.manage', 'core.permission.backup_manage');
        $app->addPermission('core.packages.manage', 'core.permission.packages_manage');
        $app->addPermission('core.demo_data.manage', 'core.permission.demo_data_manage');

        $app->addAdminMenu('core.admin.menu.settings', '/admin/settings', 'core.settings.manage', 'system');
        $app->addAdminMenu('core.admin.menu.translations', '/admin/translations', 'core.settings.manage', 'system');
        $app->addAdminMenu('core.admin.menu.payments', '/admin/payments', 'core.settings.manage', 'marketplace');
        $app->addAdminMenu('core.admin.menu.pages', '/admin/pages', 'core.pages.manage', 'content');
        $app->addAdminMenu('core.admin.menu.widgets', '/admin/widgets', 'core.settings.manage', 'content');
        $app->addAdminMenu('core.admin.menu.media', '/admin/media', 'core.media.manage', 'content');
        // The home page is pinned at the top of Administration → Seiten instead
        // of its own top-level entry - it is a page like any other now.
        if ($app->modules->enabled('requests')) {
            $app->addAdminMenu('core.admin.menu.requests', '/admin/requests', 'core.requests.manage', 'moderation');
        }
        $app->addAdminMenu('core.admin.menu.offer_page', '/admin/offer-page', 'core.settings.manage', 'content');
        $app->addAdminMenu('core.admin.menu.menu', '/admin/menu', 'core.settings.manage', 'content');
        $app->addAdminMenu('core.admin.menu.design', '/admin/design', 'core.settings.manage', 'system');
        $app->addAdminMenu('core.admin.menu.badwords', '/admin/badwords', 'core.settings.manage', 'moderation');
        $app->addAdminMenu('core.admin.menu.orders', '/admin/orders', 'core.orders.manage', 'marketplace');
        $app->addAdminMenu('core.admin.menu.messages', '/admin/messages', 'core.messages.manage', 'moderation');
        if ($app->modules->enabled('withdrawal')) {
            $app->addAdminMenu('core.admin.menu.withdrawals', '/admin/withdrawals', 'core.orders.manage', 'marketplace');
        }
        if ($app->modules->enabled('reviews')) {
            $app->addAdminMenu('core.admin.menu.reviews', '/admin/reviews', 'core.reviews.manage', 'moderation');
                    $app->addAdminMenu('core.admin.menu.account_ratings', '/admin/account-ratings', 'core.reviews.manage', 'moderation');
        }
        if ($app->modules->enabled('reports')) {
            $app->addAdminMenu('core.admin.menu.reports', '/admin/reports', 'core.reports.manage', 'moderation');
        }
        $app->addAdminMenu('core.admin.menu.offers', '/admin/offers', 'core.offers.manage', 'marketplace');
        $app->addAdminMenu('core.admin.menu.categories', '/admin/categories', 'core.categories.manage', 'marketplace');
        $app->addAdminMenu('core.admin.menu.custom_fields', '/admin/custom-fields', 'core.custom_fields.manage', 'marketplace');
        $app->addAdminMenu('core.admin.menu.providers', '/admin/providers', 'core.providers.manage', 'marketplace');
        $app->addAdminMenu('core.admin.menu.accounts', '/admin/accounts', 'core.accounts.manage', 'people');
        $app->addAdminMenu('core.admin.menu.roles', '/admin/roles', 'core.roles.manage', 'people');
        $app->addAdminMenu('core.admin.menu.extensions', '/admin/extensions', 'core.packages.manage', 'system');
        $app->addAdminMenu('core.admin.menu.modules', '/admin/modules', 'core.settings.manage', 'system');
        $app->addAdminMenu('core.admin.menu.dashboard_layout', '/admin/dashboard-layout', 'core.settings.manage', 'system');
        $app->addAdminMenu('core.admin.menu.themes', '/admin/themes', 'core.themes.manage', 'system');
        $app->addAdminMenu('core.admin.menu.handbook', '/handbook', 'core.admin.access', 'help');
        if ($app->site->isMain()) {
            $app->addAdminMenu('core.admin.menu.shop', '/admin/shop', 'core.packages.manage', 'system');
        }
        $app->addAdminMenu('core.admin.menu.demo_data', '/admin/demo-data', 'core.demo_data.manage', 'system');
        $app->addAdminMenu('core.admin.menu.tasks', '/admin/tasks', 'core.tasks.view', 'system');
        if ($app->site->isMain()) {
            $app->addAdminMenu('core.admin.menu.updates', '/admin/updates', 'core.update.manage', 'system');
        }
        $app->addAdminMenu('core.admin.menu.backup', '/admin/backup', 'core.backup.manage', 'system');
        $app->addAdminMenu('core.admin.menu.export', '/admin/export', 'core.settings.manage', 'system');
        $app->addAdminMenu('core.admin.docs.title', '/admin/docs', 'core.admin.access', 'help');
        $app->addAdminMenu('core.admin.credits.title', '/admin/credits', 'core.admin.access', 'help');
        if ($app->site->isMain()) {
            $app->addAdminMenu('core.admin.support.title', '/admin/support', 'core.packages.manage', 'help');
        }

        // Pending-action counts behind the administration header's own bell -
        // the same sections already listed in AdminController::stats()'s own
        // "wartet auf Prüfung" dashboard widget, just surfaced before an
        // administrator would otherwise stumble onto them.
        $app->addAdminNotice('core.providers.manage', static function (App $app): ?array {
            $count = $app->providers->counts()['pending'] ?? 0;

            return $count > 0 ? ['count' => $count, 'label_key' => 'core.admin.notice.providers_pending', 'link' => '/admin/providers?status=pending'] : null;
        });
        if ($app->modules->enabled('reports')) {
            $app->addAdminNotice('core.reports.manage', static function (App $app): ?array {
                $count = $app->reports->openCount();

                return $count > 0 ? ['count' => $count, 'label_key' => 'core.admin.notice.reports', 'link' => '/admin/reports'] : null;
            });
        }
        $app->addAdminNotice('core.offers.manage', static function (App $app): ?array {
            $count = $app->offers->counts()['pending'] ?? 0;

            return $count > 0 ? ['count' => $count, 'label_key' => 'core.admin.notice.offers_pending', 'link' => '/admin/offers?status=pending'] : null;
        });
        if ($app->modules->enabled('requests')) {
            $app->addAdminNotice('core.requests.manage', static function (App $app): ?array {
                $count = $app->requests->counts()['pending'] ?? 0;

                return $count > 0 ? ['count' => $count, 'label_key' => 'core.admin.notice.requests_pending', 'link' => '/admin/requests?status=pending'] : null;
            });
        }
        $app->addAdminNotice('core.messages.manage', static function (App $app): ?array {
            $count = $app->orders->flaggedMessageCount() + $app->offerMessages->flaggedCount();

            return $count > 0 ? ['count' => $count, 'label_key' => 'core.admin.notice.messages_flagged', 'link' => '/admin/messages'] : null;
        });
        $app->addAdminNotice('core.pages.manage', static function (App $app): ?array {
            $count = $app->pages->unfinishedLegal();

            return $count > 0 ? ['count' => $count, 'label_key' => 'core.admin.notice.legal_pages', 'link' => '/admin/pages'] : null;
        });
        $app->addAdminNotice('core.packages.manage', static function (App $app): ?array {
            $count = SupportNotices::unreadCount($app);

            return $count > 0 ? ['count' => $count, 'label_key' => 'core.admin.notice.support_answered', 'link' => '/admin/support'] : null;
        });

        // What Administration -> Export/Import can write to a file and read back - every one of
        // these already cleans up anything handed to it, so an imported file goes through no
        // less validation than typing the same values into the usual form by hand.
        $app->addExportable('core.design', 'core.export.design', static fn (App $app): array => $app->design->values(),
            static function ($data, App $app): void {
                $app->design->save(is_array($data) ? $data : []);
            });
        $app->addExportable('core.home', 'core.export.home', static fn (App $app): array => $app->homeLayout->blocks($app->pageBlockTypes()),
            static function ($data, App $app): void {
                $app->homeLayout->save(HomeLayout::cleanImported(is_array($data) ? $data : [], $app->pageBlockTypes()), $app->pageBlockTypes());
                $app->drafts->discard('home');
            });
        $app->addExportable('core.menu', 'core.export.menu', static fn (App $app): array => $app->customMenu->storedItems(),
            static function ($data, App $app): void {
                $app->customMenu->save(is_array($data) ? $data : []);
            });

        // Core's own sellable features, the same mechanism an extension uses
        // (Registrar::declareFeature()) - a plan can include any of these.
        $app->subscriptions->declareFeature('core.offer.auto_approve', 'core.subscriptions.feature.auto_approve');
        $app->subscriptions->declareFeature('core.provider.featured_badge', 'core.subscriptions.feature.featured_badge');
        $app->subscriptions->declareFeature('core.catalogue.priority_placement', 'core.subscriptions.feature.priority_placement');
        if ($app->modules->enabled('requests')) {
            $app->subscriptions->declareFeature('core.request.notify', 'core.subscriptions.feature.request_notify');
        }

        $app->scheduler->register(
            'core.rate-limit-cleanup',
            60,
            fn (App $app) => (new RateLimiter($app->db))->cleanup()
        );
        // Keeps Support's own bell count fresh without a license-server
        // request on every page load (App::addAdminNotice() below just
        // reads what this already cached) - a no-op where no license
        // server is configured at all.
        $app->scheduler->register('core.support-notices', 15, fn (App $app) => SupportNotices::refresh($app));
        // Deadlines of orders: what happens when nobody acts in time.
        $app->scheduler->register('core.order-deadlines', 5, fn (App $app) => $app->orders->runDeadlines($app));
        // Expired mail links and "stay logged in" tokens, and registrations
        // whose address was never confirmed within a week.
        $app->scheduler->register('core.account-cleanup', 60, function (App $app): void {
            $app->tokens->purgeExpired();
            $app->loginTokens->purgeExpired();
            $app->apiTokens->purgeExpired();
            $app->accounts->deleteUnverifiedOlderThan(7 * 86400);
            $app->notifications->purgeRead(90);
        });
        // "Fast responder" is the only badge that needs a figure nobody
        // else keeps; "top rated" reads the rating columns live.
        $app->scheduler->register('core.badges-recompute', 60, fn (App $app) => $app->badges->recomputeResponseTimes($app));
        // Offer rows a wizard created but nobody ever finished (no title was
        // ever saved for them) - the same images-then-row order as deleting
        // an offer by hand (OfferController::delete()).
        $app->scheduler->register('core.offer-draft-cleanup', 60, function (App $app): void {
            foreach ($app->offers->abandonedDraftIds(7 * 86400) as $id) {
                $app->offerImages->deleteAll($id);
                $app->offers->delete($id);
            }
        });
    }

    /**
     * Content pages take whatever one-segment address is left, so this is
     * registered after the core's and every extension's routes.
     */
    public static function registerLast(App $app): void
    {
        $app->router->get('/{slug}', [PageController::class, 'show'], Router::PUBLIC);
    }
}
