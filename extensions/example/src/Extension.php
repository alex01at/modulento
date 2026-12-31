<?php

declare(strict_types=1);

namespace Modulento\Example;

use Modulento\Core\App;
use Modulento\Core\Cookie\ConsentProvider;
use Modulento\Core\Event\AccountExport;
use Modulento\Core\Event\AccountLoggedIn;
use Modulento\Core\Extension\Extension as ExtensionContract;
use Modulento\Core\Extension\Registrar;
use Modulento\Core\Subscription\SubscriptionProvider;
use Modulento\Core\Support\Clock;
use Modulento\Core\Support\Router;
use RuntimeException;

/**
 * Reference extension: uses every registration point once, so it doubles as
 * the template for a new extension and as the end-to-end check that the
 * interface works. It records logins in its own table and shows them in
 * the administration.
 */
final class Extension implements ExtensionContract
{
    /**
     * A real billing addon (modulento-ext-abos) would never swap its own
     * provider out like this - this exists so the core's own test suite can
     * register a provider of its choosing and see the whole mechanism (the
     * core's Subscriptions facade, Router::FEATURE, OfferController's
     * quotas, the catalogue's badge and placement bonus) work end to end,
     * without a real billing addon in the test fixture. Unset, this
     * extension still demonstrates the hook itself with a harmless one
     * that grants and limits nothing.
     */
    public static ?SubscriptionProvider $subscriptionProvider = null;

    /**
     * Same reasoning as $subscriptionProvider above, for the cookie-consent
     * seam: a real consent addon (modulento-ext-cookie) never swaps its
     * provider out like this. Unset, this extension still demonstrates the
     * hook with a harmless one that never grants consent.
     */
    public static ?ConsentProvider $consentProvider = null;

    /** Set by a test to make the registration guard below refuse the next attempt. */
    public static bool $blockRegistration = false;

    /** Set by a test to see dashboardLink()'s own $visible in effect. */
    public static bool $hideDashboardLink = false;

    /** Set by a test to see adminDashboardSection()'s "empty array hides it" convention in effect. */
    public static bool $hideAdminDashboardSection = false;

    /** Set by a test to simulate a purchased one-off posting credit. */
    public static int $additionalOfferQuota = 0;

    public function register(Registrar $registrar): void
    {
        $registrar->permission('example.logins.view', 'example.permission.logins_view');

        $registrar->routes(function (Router $router): void {
            $router->get('/example', [ExampleController::class, 'index'], Router::PUBLIC);
            $router->get('/example/page', [ExampleController::class, 'page'], Router::PUBLIC);
            $router->get('/admin/example', [ExampleController::class, 'logins'], 'example.logins.view');
        });

        $registrar->adminMenu('example.admin.menu', '/admin/example', 'example.logins.view', icon: '<circle cx="12" cy="12" r="9"/><path d="M8 12h8M12 8v8"/>');
        $registrar->navigation('example.nav', '/example');
        $registrar->footerLink('example.footer_link', '/example');
        $registrar->homeSection('@example/home.twig', fn (App $app): array => ['site' => $app->siteName()]);
        // $visible omitted here (always shown) - see $blockDashboardLink
        // below for the conditional form, on dashboardLink() instead so
        // both accountLink()'s and dashboardLink()'s own $visible get
        // exercised once each.
        $registrar->accountLink('example.account_link', '/example');
        $registrar->dashboardLink('example.dashboard_link', '/example', fn (App $app): bool => !self::$hideDashboardLink);
        $registrar->adminDashboardSection('example.admin_dashboard', 'example.admin_dashboard.title', '@example/admin_dashboard.twig', fn (App $app): array => self::$hideAdminDashboardSection
            ? []
            : ['count' => 1]);
        $registrar->providerSection('@example/provider.twig', fn (array $provider, App $app): array => [
            'site' => $app->siteName(),
            'provider_name' => $provider['name'],
        ]);
        $registrar->offerSection('@example/offer.twig', fn (array $offer, App $app): array => [
            'site' => $app->siteName(),
            'offer_id' => $offer['id'],
        ]);
        $registrar->checkoutSection('@example/checkout.twig', fn (array $offer, array $input, App $app): array => [
            'offer_id' => $offer['id'],
        ]);
        // A real coupon addon (modulento-ext-coupons) would look the code up
        // against its own table; this exists only so the core's own test
        // suite can see Registrar::orderDiscount() work end to end - a 10%
        // discount for one fixed code, prorated across lines since
        // order_item.unit_price is unsigned (never a negative line).
        $registrar->orderDiscount(function (array $items, array $offer, array $input, App $app): array {
            $code = trim((string) ($input['example_discount_code'] ?? ''));
            if ($code === '') {
                return $items;
            }
            if ($code !== 'EXAMPLE10') {
                throw new RuntimeException('example.checkout.error.invalid_code');
            }

            return array_map(fn (array $item) => ['unit_price' => (int) round($item['unit_price'] * 0.9)] + $item, $items);
        });
        $registrar->cookieCategory('example.demo_cookie', 'example.cookie.label', 'example.cookie.description');
        $registrar->consentProvider(self::$consentProvider ?? new class implements ConsentProvider {
            public function granted(string $category): bool { return false; }
        });
        $registrar->cookieBanner('@example/banner.twig', fn (App $app): array => [
            'granted' => $app->consent->granted('example.demo_cookie'),
        ]);
        $registrar->bodyScript('@example/script.twig');
        // A page of its own, edited in place like the home page (/example/page?edit=1).
        // Where the blocks are kept is up to the extension; here it is one setting.
        $registrar->permission('example.page.edit', 'example.permission.page_edit');
        $registrar->blockPage('example', '/example/page', '/admin/example/page', 'example.page.edit',
            fn (): array => json_decode($registrar->app->settings->get('example.page') ?: '[]', true) ?: [],
            fn (array $blocks) => $registrar->app->settings->set('example.page', json_encode($blocks, JSON_THROW_ON_ERROR)));
        $registrar->pageBlockType('example.quote', 'example.block.quote', ['quote', 'link', 'portrait', 'tone'], '@example/block_quote.twig',
            fieldKinds: ['quote' => 'long', 'link' => 'url', 'portrait' => 'picture'],
            fieldOptions: ['tone' => fn (App $app): array => ['calm' => $app->translator->trans('example.block.quote.tone.calm'), 'loud' => $app->translator->trans('example.block.quote.tone.loud')]]);

        $registrar->shortcode('example', 'example.shortcode.usage', fn (App $app, array $args): string
            => '<span class="example-shortcode">' . htmlspecialchars('hello ' . ($args[0] ?? '') . ($args['to'] ?? ''), ENT_QUOTES) . '</span>');

        // A real anti-spam addon (modulento-ext-antispam) would check a
        // CAPTCHA answer or a disposable-email blocklist; this exists only
        // so the core's own test suite can see Registrar::registrationGuard()
        // and Registrar::registrationSection() work end to end.
        $registrar->registrationSection('@example/register.twig');
        $registrar->registrationGuard(function (array $input, App $app): void {
            if (self::$blockRegistration) {
                throw new RuntimeException('example.register.error.blocked');
            }
        });

        $registrar->subscriptionProvider(self::$subscriptionProvider ?? new class implements SubscriptionProvider {
            public function allows(int $accountId, string $feature): bool { return false; }
            public function grants(int $accountId, string $feature): bool { return false; }
            public function offerLimit(int $accountId, string $offerType): ?int { return 0; }
            public function imageLimit(int $accountId): ?int { return 0; }
            public function accountIdsWithFeature(string $feature): array { return []; }
            public function activePlans(): array { return []; }
            public function plans(): array { return []; }
            public function current(int $accountId): ?array { return null; }
            public function setQuantity(int $accountId, int $quantity): void { }
        });

        $registrar->additionalOfferQuota(fn (int $accountId, string $offerType, App $app): int => self::$additionalOfferQuota);

        $registrar->listen(AccountLoggedIn::class, function (AccountLoggedIn $event, App $app): void {
            $stmt = $app->db->prepare('INSERT INTO x_example_login (account_id, logged_in_at) VALUES (:id, :now)');
            $stmt->execute(['id' => $event->accountId, 'now' => Clock::now()]);
        });

        $registrar->listen(AccountExport::class, function (AccountExport $event, App $app): void {
            $stmt = $app->db->prepare('SELECT logged_in_at FROM x_example_login WHERE account_id = :id ORDER BY id');
            $stmt->execute(['id' => $event->accountId]);
            $event->add('example', ['logins' => $stmt->fetchAll(\PDO::FETCH_COLUMN)]);
        });

        $registrar->task('example.prune-logins', 1440, function (App $app): void {
            $stmt = $app->db->prepare('DELETE FROM x_example_login WHERE logged_in_at < :before');
            $stmt->execute(['before' => Clock::now(-30 * 86400)]);
        });
    }
}
