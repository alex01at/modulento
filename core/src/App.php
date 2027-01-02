<?php

declare(strict_types=1);

namespace Modulento\Core;

use Modulento\Core\Account\Accounts;
use Modulento\Core\Account\AccountIdentities;
use Modulento\Core\Account\GoogleLogin;
use Modulento\Core\Account\Avatars;
use Modulento\Core\Account\BillingProfile;
use Modulento\Core\Account\IdentityVerification;
use Modulento\Core\Support\AdminLog;
use Modulento\Core\Support\BadWords;
use Modulento\Core\Support\Backups;
use Modulento\Core\Support\Design;
use Modulento\Core\Support\Branding;
use Modulento\Core\Support\MessageSeen;
use Modulento\Core\Account\ApiTokens;
use Modulento\Core\Account\LoginTokens;
use Modulento\Core\Account\Preferences;
use Modulento\Core\Account\Roles;
use Modulento\Core\Account\Tokens;
use Modulento\Core\Catalogue\Categories;
use Modulento\Core\CustomField\CustomFields;
use Modulento\Core\Catalogue\OfferImages;
use Modulento\Core\Catalogue\OfferMessages;
use Modulento\Core\Content\CustomMenu;
use Modulento\Core\Content\Drafts;
use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Content\OfferLayout;
use Modulento\Core\Content\Widgets;
use Modulento\Core\Catalogue\Offers;
use Modulento\Core\Content\Pages;
use Modulento\Core\Cookie\Consent;
use Modulento\Core\License\LicenseKeys;
use Modulento\Core\Site\Site;
use Modulento\Core\Extension\ExtensionManager;
use Modulento\Core\Media\Library;
use Modulento\Core\Notification\Notifications;
use Modulento\Core\Order\OrderFiles;
use Modulento\Core\Order\Orders;
use Modulento\Core\Order\Withdrawals;
use Modulento\Core\Report\Reports;
use Modulento\Core\Request\RequestApplications;
use Modulento\Core\Request\RequestFlow;
use Modulento\Core\Request\Requests;
use Modulento\Core\Package\Packages;
use Modulento\Core\Payment\Payments;
use Modulento\Core\Payment\PaypalPayment;
use Modulento\Core\Payment\StripePayment;
use Modulento\Core\Payment\TransferPayment;
use Modulento\Core\Provider\Badges;
use Modulento\Core\Provider\Providers;
use Modulento\Core\Review\AccountRatings;
use Modulento\Core\Review\Reviews;
use Modulento\Core\Subscription\Subscriptions;
use Modulento\Core\Support\AdminDashboard;
use Modulento\Core\Support\AdminOverview;
use Modulento\Core\Support\Modules;
use Modulento\Core\Support\Auth;
use Modulento\Core\Support\CurlHttpClient;
use Modulento\Core\Support\Events;
use Modulento\Core\Support\HttpClient;
use Modulento\Core\Support\Locales;
use Modulento\Core\Support\Mailer;
use Modulento\Core\Support\PackageSignature;
use Modulento\Core\Support\ReleaseClient;
use Modulento\Core\Support\ReleaseSource;
use Modulento\Core\Support\ReleaseSourceResolver;
use Modulento\Core\Support\LicenseServerClient;
use Modulento\Core\Support\LocalTime;
use Modulento\Core\Support\Router;
use Modulento\Core\Support\Scheduler;
use Modulento\Core\Support\Secrets;
use Modulento\Core\Support\Settings;
use Modulento\Core\Support\Translator;
use Modulento\Core\Support\View;
use Modulento\Core\Theme\ThemeManager;
use PDO;

/**
 * The one object handed to controllers, task handlers and extensions. It
 * holds the core services; there is no container and no auto-wiring.
 */
final class App
{
    /**
     * Version of the interface extensions are written against (Registrar,
     * Router, the services on this class). An extension states the version
     * it needs in extension.json and is not loaded on a mismatch.
     */
    public const API_VERSION = 1;

    /** Offers per type without a billing addon: for an approved provider, and before the approval. */
    private const MAX_OFFERS = 100;
    private const MAX_OFFERS_UNAPPROVED = 3;

    public readonly Events $events;
    public readonly Scheduler $scheduler;
    public readonly Router $router;
    public readonly Auth $auth;
    public readonly Translator $translator;
    public readonly ExtensionManager $extensions;
    public readonly Settings $settings;
    /** This site's time zone: turns recorded times (UTC) into local ones, and knows "now" and "today" here. */
    public readonly LocalTime $localTime;
    public readonly ThemeManager $themes;
    public readonly Accounts $accounts;
    public readonly Tokens $tokens;
    public readonly LoginTokens $loginTokens;
    public readonly ApiTokens $apiTokens;
    public readonly Mailer $mailer;
    public readonly Locales $locales;
    public readonly Pages $pages;
    public readonly Providers $providers;
    public readonly Roles $roles;
    public readonly Categories $categories;
    public readonly CustomFields $customFields;
    public readonly Offers $offers;
    public readonly OfferImages $offerImages;
    public readonly Orders $orders;
    public readonly OrderFiles $orderFiles;
    public readonly Withdrawals $withdrawals;
    public readonly Reports $reports;
    public readonly Modules $modules;
    public readonly AdminDashboard $adminDashboard;
    public readonly AdminOverview $adminOverview;
    public readonly Avatars $avatars;
    public readonly Branding $branding;
    public readonly Library $media;
    public readonly OfferMessages $offerMessages;
    public readonly BadWords $badWords;
    public readonly HomeLayout $homeLayout;
    public readonly Drafts $drafts;
    /** The page whose draft this request shows instead of what is published (see useDraft()); null for visitors. */
    public ?string $draftScope = null;
    /** This request shows a draft the way visitors would see it, without the editing tools ("?preview=1"). */
    public bool $previewing = false;
    public readonly Design $design;
    public readonly OfferLayout $offerLayout;
    public readonly CustomMenu $customMenu;
    public readonly AdminLog $adminLog;
    public readonly Widgets $widgets;
    public readonly MessageSeen $messageSeen;
    public readonly Subscriptions $subscriptions;
    public readonly Preferences $preferences;
    public readonly Reviews $reviews;
    public readonly AccountRatings $accountRatings;
    public readonly Packages $packages;
    public readonly Payments $payments;
    public readonly IdentityVerification $identityVerification;
    public readonly BillingProfile $billingProfile;
    public readonly Badges $badges;
    public readonly Notifications $notifications;
    public readonly Requests $requests;
    public readonly RequestApplications $requestApplications;
    public readonly AccountIdentities $accountIdentities;
    public readonly Secrets $secrets;
    public readonly Consent $consent;
    public readonly LicenseKeys $licenseKeys;
    /** The website this request belongs to; an installation can serve several. */
    public readonly Site $site;
    public readonly Backups $backups;
    /**
     * Where a release of the core or of a package comes from: the
     * configured license server first where one is set (a pure speedup/
     * fallback, see ReleaseSourceResolver's own doc comment), GitHub
     * otherwise or whenever the license server has nothing for that
     * repository. Shared by Packages and by every Updater this app
     * builds (UpdateChecks, UpdateController), so there is exactly one
     * place that decides this, not one per caller.
     */
    public readonly ReleaseSource $releaseSource;
    public readonly PackageSignature $packageSignature;
    private HttpClient $socialLoginHttp;

    /** The request path without its language prefix - what routes are matched against. */
    public string $path = '/';
    /** Set when the request should be answered with a redirect to its one proper address. */
    public ?string $redirect = null;
    /**
     * The current page's path in other languages, where it differs from
     * $path (a page whose slug is translated). Set by the controller.
     *
     * @var array<string, string> locale => path without prefix
     */
    public array $alternatePaths = [];

    private ?View $view = null;
    /** @var array<int, array{label_key: string, path: string, permission: string}> */
    private array $adminMenu = [];
    /** Entries outside the "marketplace" section that only make sense with one, see hasMarketplace(). */
    private const MARKETPLACE_PATHS = ['/admin/requests', '/admin/offer-page', '/admin/reviews', '/admin/account-ratings'];
    /** @var array<string, string> menu group id => language key overriding "core.admin.group.<id>" */
    private array $adminGroupLabels = [];
    /** @var array<int, array{permission: string, provider: \Closure}> */
    private array $adminNotices = [];
    /** @var list<array{label_key: string, permission: string, provider: \Closure, placeholder_key: ?string}> */
    private array $adminSearches = [];
    /** @var list<\Closure> */
    private array $additionalOfferQuotaProviders = [];
    /** @var array<int, array{label_key: string, path: string}> */
    private array $navigation = [];
    /** @var array<int, array{label_key: string, path: string}> */
    private array $footerLinks = [];
    /** @var array<string, \Closure> offer type id => demo-offer generator */
    private array $demoOfferGenerators = [];
    /** @var array<string, array{label_key: string, export: \Closure, import: \Closure}> */
    private array $exportables = [];
    /** @var array<int, array{template: string, data: \Closure}> */
    private array $adminAccountSections = [];
    /** @var array<int, array{template: string, data: \Closure}> */
    private array $adminProviderSections = [];
    /** @var array<int, array{template: string, data: ?\Closure}> */
    private array $homeSections = [];
    /** @var array<int, array{template: string, data: \Closure}> */
    private array $providerSections = [];
    /** @var array<int, array{template: string, data: \Closure}> */
    private array $offerSections = [];
    /** @var array<int, array{template: string, data: \Closure}> */
    private array $dashboardSections = [];
    /** @var array<int, array{template: string, data: \Closure}> */
    private array $checkoutSections = [];
    /** @var array<int, \Closure> */
    private array $orderDiscounts = [];
    /** @var array<int, array{template: string, data: ?\Closure}> */
    private array $cookieBanners = [];
    /** @var array<int, array{template: string, data: ?\Closure}> */
    private array $bodyScripts = [];
    /** @var array<int, array{id: string, label_key: string, features: string[], offer_limits: array<string, int>, max_images_per_offer: ?int, per_seat: bool, min_quantity: int}> */
    private array $planTemplates = [];
    /** @var array<int, \Closure> */
    private array $registrationGuards = [];
    /** @var array<int, array{template: string, data: ?\Closure}> */
    private array $registrationSections = [];
    /** @var array<int, array{label_key: string, path: string, visible: ?\Closure}> */
    private array $accountLinks = [];
    /** @var array<int, array{label_key: string, path: string, visible: ?\Closure}> */
    private array $dashboardLinks = [];
    /** @var array<string, true> item name => suppressed - see Registrar::suppressAccountDefault() */
    private array $suppressedAccountDefaults = [];
    /** @var array<string, string> permission name => label key */
    private array $permissions = [];
    /** @var array<string, array{label_key: string, text_fields: string[], template: string, data: ?\Closure}> block type id => its schema */
    private array $pageBlockTypes = [];

    /** @var array<string, array{path: string, base: string, permission: string, load: \Closure, save: \Closure}> pages of extensions built from blocks, by scope ("ext:<id>") */
    private array $blockPages = [];
    /** @var array<string, array{render: \Closure, usage_key: string}> */
    private array $shortcodes = [];

    public function __construct(public readonly array $config, public readonly PDO $db, string $locale = 'en')
    {
        $this->events = new Events();
        $this->scheduler = new Scheduler($db);
        $this->auth = new Auth($db);
        $this->translator = new Translator($locale, $config['app']['name']);
        $root = $config['app']['root'];
        $this->site = $config['site'] ?? Site::main($root);
        // Tests point these at folders of their own.
        $extensionsDir = $config['app']['extensions'] ?? $root . '/extensions';
        $themesDir = $config['app']['themes'] ?? $root . '/themes';
        $this->extensions = new ExtensionManager($db, $extensionsDir, $this->site->allowedExtensions());
        $this->settings = new Settings($db);
        $this->localTime = new LocalTime($this->settings);
        $this->locales = new Locales($this->settings, $config['app']['root'] . '/core/lang');
        $this->pages = new Pages($db, $this->locales);
        $this->providers = new Providers($db, $this->settings, $this->locales);
        $this->roles = new Roles($db);
        $this->categories = new Categories($db, $this->locales);
        $this->customFields = new CustomFields($db, $this->locales, $this->settings);
        $this->offers = new Offers($db, $this->settings, $this->locales);
        $this->orders = new Orders($db);
        $this->requests = new Requests($db, $this->settings);
        $this->requestApplications = new RequestApplications($db);
        // Core's own order flow, registered the same direct way as the
        // payment methods just below - not through an extension's Registrar.
        $this->orders->registerFlow(new RequestFlow());
        $this->payments = new Payments(
            $db,
            $this->settings,
            $this->orders,
            new Secrets($config['app']['secret_key'] ?? $root . '/var/secret.key'),
            // Tests put a stand-in here that answers without any network.
            $config['payment']['http'] ?? new CurlHttpClient()
        );
        $this->orders->registerPaymentMethod(new TransferPayment());
        $this->orders->registerPaymentMethod(new PaypalPayment());
        $this->orders->registerPaymentMethod(new StripePayment());
        $this->withdrawals = new Withdrawals($db);
        $this->reports = new Reports($db);
        $this->modules = new Modules($this->settings);
        $this->adminDashboard = new AdminDashboard($this->settings);
        $this->adminOverview = new AdminOverview();
        $this->notifications = new Notifications($db, $this->modules);
        $this->subscriptions = new Subscriptions();
        $this->consent = new Consent();
        $this->badWords = new BadWords($this->settings);
        $this->homeLayout = new HomeLayout($this->settings, fn (): ?string => $this->themes->activeFile('home-layout.json'), fn (): bool => $this->hasMarketplace());
        $this->drafts = new Drafts($db, $this->settings, $this->homeLayout, $this->pages, fn (): array => $this->pageBlockTypes(), fn (string $scope): ?array => $this->blockPages[$scope] ?? null);
        $this->widgets = new Widgets($this->settings);
        $this->design = new Design($this->settings);
        $this->offerLayout = new OfferLayout($this->settings);
        $this->customMenu = new CustomMenu($this->settings);
        $this->adminLog = new AdminLog($db);
        $this->messageSeen = new MessageSeen($db);
        $this->reviews = new Reviews($db, $this->badWords);
        $this->accountRatings = new AccountRatings($db, $this->badWords);
        $this->orderFiles = new OrderFiles($db, ($config['app']['uploads'] ?? $config['app']['root'] . '/var/uploads') . '/orders');
        $this->offerImages = new OfferImages($db, ($config['app']['uploads'] ?? $config['app']['root'] . '/var/uploads') . '/offers');
        $this->themes = new ThemeManager($themesDir, $this->settings, $this->site->allowedThemes());
        $this->secrets = new Secrets($config['app']['secret_key'] ?? $root . '/var/secret.key');
        $this->licenseKeys = new LicenseKeys($db, $this->secrets);
        $this->backups = Backups::of($this->site, $db);
        $licenseServerUrl = (string) ($config['update']['license_server'] ?? '');
        $this->releaseSource = new ReleaseSourceResolver(
            new ReleaseClient($config['update']['token'] ?? ''),
            $licenseServerUrl !== '' ? new LicenseServerClient(
                $config['update']['license_http'] ?? new CurlHttpClient(),
                $licenseServerUrl,
                (string) ($config['app']['url'] ?? ''),
                $this->licenseKeys
            ) : null,
            $licenseServerUrl
        );
        $this->packageSignature = PackageSignature::official();
        $this->packages = new Packages(
            $db,
            $this->releaseSource,
            $extensionsDir,
            $themesDir,
            $config['app']['work'] ?? $root . '/var/updates',
            $config['packages']['sources'] ?? [],
            $this->packageSignature,
            // VERSION only exists inside a release package.
            is_file($root . '/VERSION') ? (trim((string) file_get_contents($root . '/VERSION')) ?: '0.0.0') : '0.0.0',
            $this->site->isMain()
        );
        $this->avatars = new Avatars($db, ($config['app']['uploads'] ?? $config['app']['root'] . '/var/uploads') . '/avatars');
        $this->branding = new Branding($this->settings, ($config['app']['uploads'] ?? $config['app']['root'] . '/var/uploads') . '/branding');
        $this->offerMessages = new OfferMessages($db);
        $this->media = new Library($db, ($config['app']['uploads'] ?? $config['app']['root'] . '/var/uploads') . '/media');
        $this->preferences = new Preferences($db);
        $this->accounts = new Accounts($db);
        $this->identityVerification = new IdentityVerification($db, ($config['app']['uploads'] ?? $config['app']['root'] . '/var/uploads') . '/identity');
        $this->billingProfile = new BillingProfile($db);
        $this->badges = new Badges($db, $this->settings);
        $this->tokens = new Tokens($db);
        $this->accountIdentities = new AccountIdentities($db);
        $this->socialLoginHttp = $config['social_login']['http'] ?? new CurlHttpClient();
        $this->loginTokens = new LoginTokens($db);
        $this->apiTokens = new ApiTokens($db);
        $this->mailer = new Mailer($this);
        $this->router = new Router($this);
    }

    /**
     * The address of a path of this site in a language (the current one
     * unless given). Every link, form action and redirect goes through
     * this, which is what keeps a visitor in their language.
     */
    public function url(string $path, ?string $locale = null, bool $absolute = false): string
    {
        $url = $this->locales->prefix($path, $locale ?? $this->translator->locale());

        return $absolute ? $this->config['app']['url'] . $url : $url;
    }

    /** The version of this installation, or "0.0.0" outside a release package (a working copy from git). */
    public function coreVersion(): string
    {
        $file = $this->config['app']['root'] . '/VERSION';

        return is_file($file) ? (trim((string) file_get_contents($file)) ?: '0.0.0') : '0.0.0';
    }

    /** Set in the administration; APP_NAME from .env until then. */
    public function siteName(): string
    {
        return $this->settings->get('core.site_name', $this->config['app']['name']);
    }

    /**
     * Built on first use, after every extension has been loaded, because
     * the template folders depend on the enabled extensions.
     */
    public function view(): View
    {
        return $this->view ??= new View($this);
    }

    /**
     * The design stylesheet's full text - design values, every block's own
     * background/text style (home and every normal page alike), the
     * maintenance page's background. The one place DesignController::stylesheet(),
     * designUrl() and draftCss() all get this from - one formula, not three copies of it.
     *
     * @param ?list<array<string, mixed>> $home blocks to use instead of the stored ones of the home page (its draft)
     * @param array<int, list<array<string, mixed>>> $pages the same for content pages, by page id
     */
    public function designCss(?array $home = null, array $pages = [], array $blockPages = []): string
    {
        $extra = $this->pageBlockTypes();

        return $this->design->css()
            . HomeLayout::cssFor($home ?? $this->homeLayout->blocks($extra)) . $this->pages->blockCss($extra, $pages)
            . implode('', array_map(
                fn (string $scope, array $page): string => HomeLayout::cssFor($blockPages[$scope] ?? HomeLayout::normalise(($page['load'])(), $extra)),
                array_keys($this->blockPages),
                $this->blockPages
            ))
            . \Modulento\Core\Controller\DesignController::maintenanceCss((string) $this->settings->get('core.maintenance_background'));
    }

    /**
     * The design stylesheet's own URL, named after its content, so any of
     * it changing busts the cache.
     */
    public function designUrl(): string
    {
        return '/design/' . substr(sha1($this->designCss()), 0, 16) . '.css';
    }

    /**
     * Shows the draft of a page in this request, if the account may edit the page and
     * asked to: "?edit=1", or "?preview=1" for what visitors would see. The one place
     * that decides it - the blocks, the title and the stylesheet all follow draftScope.
     */
    public function useDraft(string $scope, string $permission): ?string
    {
        $asked = ($_GET['edit'] ?? '') === '1' || ($_GET['preview'] ?? '') === '1';
        if ($asked && $this->auth->can($permission) && $this->auth->impersonator() === null) {
            $this->draftScope = $scope;
            $this->previewing = ($_GET['edit'] ?? '') !== '1';
            if ($this->previewing && !headers_sent()) {
                // The editor shows this in a frame as wide as a phone or a tablet.
                Support\SecurityHeaders::send(framed: true);
                header('Cache-Control: no-store');
            }
        }

        return $this->draftScope;
    }

    /**
     * The blocks of a page ready to be shown, from its draft when this request shows that.
     *
     * @return list<array<string, mixed>>
     */
    public function draftView(string $scope, bool $includeHidden): array
    {
        $extra = $this->pageBlockTypes();
        $locale = $this->translator->locale();
        $default = $this->locales->default();
        $blocks = $this->draftScope === $scope ? ($this->drafts->document($scope)['blocks'] ?? null) : null;
        $pageId = Drafts::pageId($scope);
        if (isset($this->blockPages[$scope])) {
            // The same view as a content page's, only the blocks come from elsewhere.
            return $this->pages->view(0, $locale, $default, $includeHidden, $extra, $blocks ?? HomeLayout::normalise(($this->blockPages[$scope]['load'])(), $extra));
        }

        return $pageId === null
            ? $this->homeLayout->view($locale, $default, fn (string $key, array $params = []) => $this->translator->trans($key, $params), $this->siteName(), $includeHidden, $extra, $blocks)
            : $this->pages->view($pageId, $locale, $default, $includeHidden, $extra, $blocks);
    }

    /** designCss() with the blocks of a page's draft in place of the published ones. */
    public function draftCss(string $scope): string
    {
        $blocks = $this->drafts->document($scope)['blocks'] ?? null;
        $pageId = Drafts::pageId($scope);
        if (isset($this->blockPages[$scope])) {
            return $this->designCss(null, [], $blocks === null ? [] : [$scope => $blocks]);
        }

        return $pageId === null ? $this->designCss($blocks) : $this->designCss(null, $blocks === null ? [] : [$pageId => $blocks]);
    }

    /**
     * A page of an extension that is edited like the home page, see Registrar::blockPage().
     *
     * @param \Closure(): array $load
     * @param \Closure(array): void $save
     */
    public function addBlockPage(string $id, string $path, string $base, string $permission, \Closure $load, \Closure $save): void
    {
        $this->blockPages['ext:' . $id] = ['path' => $path, 'base' => $base, 'permission' => $permission, 'load' => $load, 'save' => $save];
    }

    /** @return array<string, array{path: string, base: string, permission: string, load: \Closure, save: \Closure}> by scope */
    public function blockPages(): array
    {
        return $this->blockPages;
    }

    /** The page behind an editing address ("/admin/home", "/admin/pages/3/blocks", one of an extension) or an address below it; null for one without drafts. */
    public function layoutScope(string $path): ?string
    {
        foreach ($this->blockPages as $scope => $page) {
            if ($path === $page['base'] || str_starts_with($path, $page['base'] . '/')) {
                return $scope;
            }
        }
        if ($path === '/admin/home' || str_starts_with($path, '/admin/home/')) {
            return 'home';
        }

        return preg_match('#^/admin/pages/(\d+)/blocks(?:/|$)#', $path, $match) === 1 ? 'page:' . $match[1] : null;
    }

    /** The editing address of a page, the other way round. */
    public function layoutBase(string $scope): string
    {
        $pageId = Drafts::pageId($scope);

        return $this->blockPages[$scope]['base'] ?? ($pageId === null ? '/admin/home' : '/admin/pages/' . $pageId . '/blocks');
    }

    public function layoutPermission(string $scope): string
    {
        return $this->blockPages[$scope]['permission'] ?? (Drafts::pageId($scope) === null ? 'core.settings.manage' : 'core.pages.manage');
    }

    /** Where draftCss() is served, named after its content like designUrl(). */
    public function draftDesignUrl(string $scope): string
    {
        return $this->layoutBase($scope) . '/design/' . substr(sha1($this->draftCss($scope)), 0, 16) . '.css';
    }

    /**
     * The sections of the administration's menu, in this order. An entry
     * names its section; one without a known section goes to "more".
     */
    public const ADMIN_GROUPS = ['content', 'marketplace', 'moderation', 'people', 'more', 'system', 'help'];

    /**
     * @param ?string $icon Inhalt eines <svg>-Icons (z. B. "<circle .../><path .../>",
     *   dieselbe Form wie core's eigene Icon-Shapes in _icons.twig), ohne das
     *   umschließende <svg>-Element selbst - das übernimmt die Sidebar/Kopfzeile
     *   einheitlich. Ohne Angabe bleibt es beim neutralen Default-Icon.
     */
    public function addAdminMenu(string $labelKey, string $path, string $permission, string $group = 'more', ?string $icon = null): void
    {
        $this->adminMenu[] = [
            'label_key' => $labelKey, 'path' => $path, 'permission' => $permission,
            'group' => in_array($group, self::ADMIN_GROUPS, true) ? $group : 'more',
            'icon' => $icon,
        ];
    }

    /**
     * The "marketplace" section is catalogue-specific (offers, categories,
     * providers, orders, payments) - left out entirely for an app that
     * registers no offer type at all (e.g. a club or a blog), the same
     * condition as the `has_catalogue()` Twig function.
     *
     * @return array<int, array{label_key: string, path: string, permission: string, group: string, icon: ?string}>
     */
    public function adminMenu(): array
    {
        if ($this->offers->types() !== []) {
            return $this->adminMenu;
        }
        $hidden = $this->hasMarketplace() ? [] : self::MARKETPLACE_PATHS;

        return array_values(array_filter(
            $this->adminMenu,
            fn (array $item) => $item['group'] !== 'marketplace' && !in_array($item['path'], $hidden, true)
        ));
    }

    /**
     * Whether people offer something to each other here at all. A fresh
     * installation has no app yet and is not taken for a marketplace: menus,
     * settings and the start page leave out what only one would need. An app
     * without an offer type of its own (business cards, say) still counts,
     * unless it hides the provider side altogether, like a club does.
     * The public lists of offers, providers and requests do not exist then
     * either (Router); single pages, orders and all data stay as they are. Not to be asked from an extension's
     * register(): others may not be loaded yet.
     */
    public function hasMarketplace(): bool
    {
        if ($this->offers->types() !== []) {
            return true;
        }
        if ($this->accountDefaultHidden('provider')) {
            return false;
        }
        foreach ($this->extensions->loaded() as $manifest) {
            if ($manifest->type === 'app') {
                return true;
            }
        }

        return false;
    }

    /**
     * The blocks an administrator can add to a page, with the language key of
     * their name: catalogue blocks only where there is a catalogue. Ones
     * already on a page stay there either way.
     *
     * @return array<string, string>
     */
    public function addableBlockTypes(): array
    {
        return array_diff_key(
            HomeLayout::typeLabels($this->pageBlockTypes()),
            $this->hasMarketplace() ? [] : array_flip(HomeLayout::MARKETPLACE_TYPES)
        );
    }

    /**
     * Renames a menu section for the rest of this request - what "the
     * marketplace" is called is inherently app-specific (a job board calls
     * it something else than an auction house), unlike the other sections,
     * which stay the same regardless of which app is active. Meant for an
     * app (Registrar::adminMenuGroupLabel()'s own doc comment explains
     * why that needs no extra condition at the call site); an unknown
     * group name is ignored, same as addAdminMenu() falling back silently.
     */
    public function setAdminMenuGroupLabel(string $group, string $labelKey): void
    {
        if (in_array($group, self::ADMIN_GROUPS, true)) {
            $this->adminGroupLabels[$group] = $labelKey;
        }
    }

    /** @return array<string, string> menu group id => language key, only for a group actually renamed */
    public function adminMenuGroupLabels(): array
    {
        return $this->adminGroupLabels;
    }

    /**
     * A pending-action count the administration's notification bell should
     * show, e.g. open content reports - alongside whatever the core itself
     * already watches for. Checked fresh whenever the bell's badge or panel
     * is asked for (Controller\AdminNoticeController); $provider returns
     * null, or a count of 0, when there is nothing to show right now.
     *
     * @param Closure(App): ?array{count: int, label_key: string, link: string} $provider
     */
    public function addAdminNotice(string $permission, \Closure $provider): void
    {
        $this->adminNotices[] = ['permission' => $permission, 'provider' => $provider];
    }

    /** One more kind of result for the administration's search box (Registrar::adminSearch()). */
    public function addAdminSearch(string $labelKey, string $permission, \Closure $provider, ?string $placeholderKey = null): void
    {
        $this->adminSearches[] = ['label_key' => $labelKey, 'permission' => $permission, 'provider' => $provider, 'placeholder_key' => $placeholderKey];
    }

    /** @return list<array{label_key: string, permission: string, provider: \Closure, placeholder_key: ?string}> only what the account may use */
    public function adminSearches(): array
    {
        return array_values(array_filter($this->adminSearches, fn (array $search) => $this->auth->can($search['permission'])));
    }

    /**
     * One-off offers an account may post beyond what its subscription plan
     * already allows for the type - e.g. a posting credit sold without any
     * plan (Registrar::additionalOfferQuota()). Summed across every
     * extension that registered one; OfferController adds this on top of
     * the plan's own number, never in place of it.
     *
     * @param \Closure(int $accountId, string $offerType, App $app): int $provider
     */
    public function addAdditionalOfferQuota(\Closure $provider): void
    {
        $this->additionalOfferQuotaProviders[] = $provider;
    }

    /** The sum every registered provider above answers for this account and type; 0 with none registered. */
    public function additionalOfferQuota(int $accountId, string $offerType): int
    {
        $total = 0;
        foreach ($this->additionalOfferQuotaProviders as $provider) {
            $total += $provider($accountId, $offerType, $this);
        }

        return $total;
    }

    /**
     * How many offers of this type the provider's account may have. Without
     * a billing addon installed, the old approval-status default applies,
     * as it always has; with one, the active plan decides alone - including
     * when that plan simply never set a number for this type, which means
     * no limit (unlike having no plan at all, which means none allowed).
     * Either way, Registrar::additionalOfferQuota() can add a one-off
     * amount on top (a purchased posting credit, say) - never in place of
     * the number above, and never once that number is already unlimited.
     */
    public function offerQuota(array $provider, string $typeId): ?int
    {
        $accountId = (int) $provider['account_id'];
        $extra = $this->additionalOfferQuota($accountId, $typeId);

        if (!$this->subscriptions->hasProvider()) {
            return ($provider['status'] === 'approved' ? self::MAX_OFFERS : self::MAX_OFFERS_UNAPPROVED) + $extra;
        }

        $base = $this->subscriptions->offerLimit($accountId, $typeId);

        return $base === null ? null : $base + $extra;
    }

    /**
     * Which wording fits the quota offerQuota() just computed: the
     * "approval" reason only applies without a billing addon installed -
     * once one is, the limit comes entirely from the account's plan, and
     * provider approval has nothing to do with it.
     */
    public function offerQuotaErrorKey(): string
    {
        return $this->subscriptions->hasProvider() ? 'core.offer.error.too_many_plan' : 'core.offer.error.too_many';
    }

    /** How many more offers of this type the provider may add - for an extension that creates offers itself, e.g. an import; null means no limit. */
    public function offerQuotaLeft(array $provider, string $typeId): ?int
    {
        $max = $this->offerQuota($provider, $typeId);

        return $max === null ? null : max(0, $max - $this->offers->listAll((int) $provider['id'], null, 1, 1, $typeId)['total']);
    }

    /** @return array<int, array{count: int, label_key: string, link: string}> every notice the current admin may see and that has something to show right now */
    public function adminNotices(): array
    {
        $notices = [];
        foreach ($this->adminNotices as $notice) {
            if (!$this->auth->can($notice['permission'])) {
                continue;
            }
            $result = ($notice['provider'])($this);
            if ($result !== null && $result['count'] > 0) {
                $notices[] = $result;
            }
        }

        return $notices;
    }

    /** An entry of the site's main menu that an extension brings along. */
    public function addNavigation(string $labelKey, string $path): void
    {
        $this->navigation[] = ['label_key' => $labelKey, 'path' => $path];
    }

    /** @return array<int, array{label_key: string, path: string}> */
    public function navigation(): array
    {
        return $this->navigation;
    }

    /**
     * A part of the configuration an administrator built by hand that can
     * be written to a file and read back - to back it up, or to carry it
     * over to another installation: a key unique across the core and
     * every extension (an extension's own is prefixed with its id by
     * Registrar::exportable()), a language key naming it in the
     * export/import screen, and the pair of closures that produce and
     * apply it. $export returns whatever is JSON-serialisable (the exact
     * shape is this key's own business); $import gets exactly that back
     * and is expected to apply it the same way saving it by hand would -
     * every one of the core's own (Design::save(), HomeLayout::save(),
     * CustomMenu::save()) already cleans up anything it is handed, so an
     * imported file is no less safe than typing the same values in by hand.
     *
     * @param \Closure(App): mixed $export
     * @param \Closure(mixed, App): void $import
     */
    public function addExportable(string $key, string $labelKey, \Closure $export, \Closure $import): void
    {
        $this->exportables[$key] = ['label_key' => $labelKey, 'export' => $export, 'import' => $import];
    }

    /** @return array<string, array{label_key: string, export: \Closure, import: \Closure}> */
    public function exportables(): array
    {
        return $this->exportables;
    }

    /** An entry of the site's footer that an extension brings along, e.g. a link to "FAQ". */
    public function addFooterLink(string $labelKey, string $path): void
    {
        $this->footerLinks[] = ['label_key' => $labelKey, 'path' => $path];
    }

    /** @return array<int, array{label_key: string, path: string}> */
    public function footerLinks(): array
    {
        return $this->footerLinks;
    }

    /**
     * Whether at least one registered offer type can actually become an
     * order - unlike a catalogue existing at all (an app can have offer
     * types with no OrderFlow, e.g. jobs: postings, but applications, not
     * orders). Account pages use this to hide order-related sections that
     * would otherwise always stay empty.
     */
    public function hasOrderFlow(): bool
    {
        foreach (array_keys($this->offers->types()) as $type) {
            if ($this->orders->flowForOfferType($type) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A way for an extension's offer type to take part in Administration →
     * Demo data: given a provider and, where one exists, a category, it
     * creates one demo offer of its own type and returns the new offer's
     * id (already published), or null if it could not.
     *
     * @param \Closure(App, int, ?int): ?int $generate
     */
    public function addDemoOfferGenerator(string $offerTypeId, \Closure $generate): void
    {
        $this->demoOfferGenerators[$offerTypeId] = $generate;
    }

    /** @return array<string, \Closure> offer type id => generator */
    public function demoOfferGenerators(): array
    {
        return $this->demoOfferGenerators;
    }

    /**
     * A template an extension wants shown on the administration's own
     * account detail page (Administration → Accounts → one account) - e.g.
     * a billing addon's plan-assignment form. $data gets the raw account
     * row and runs only when that page is shown.
     *
     * @param \Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function addAdminAccountSection(string $template, \Closure $data): void
    {
        $this->adminAccountSections[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: \Closure}> unresolved - the caller supplies the account */
    public function adminAccountSections(): array
    {
        return $this->adminAccountSections;
    }

    /**
     * A template an extension wants shown on the administration's own
     * provider detail page (Administration → Providers → one provider) -
     * e.g. a catalogue app's own company profile (industry, logo, pitch)
     * that has no other place to be reviewed from. $data gets the raw
     * provider row and runs only when that page is shown.
     *
     * @param \Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function addAdminProviderSection(string $template, \Closure $data): void
    {
        $this->adminProviderSections[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: \Closure}> unresolved - the caller supplies the provider */
    public function adminProviderSections(): array
    {
        return $this->adminProviderSections;
    }

    /**
     * A template an extension wants shown on the home page.
     *
     * @param \Closure(App): array<string, mixed>|null $data what the template gets, fetched only when the home page is shown
     */
    public function addHomeSection(string $template, ?\Closure $data = null): void
    {
        $this->homeSections[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: array<string, mixed>}> */
    public function homeSections(): array
    {
        return array_map(
            fn (array $section) => ['template' => $section['template'], 'data' => $section['data'] !== null ? ($section['data'])($this) : []],
            $this->homeSections
        );
    }

    /**
     * A new kind of block an admin can add to the home page or any other
     * page, alongside the built-in ones (hero, text, ...).
     */
    public function addPageBlockType(string $id, string $labelKey, array $textFields, string $template, ?\Closure $data = null, array $fieldKinds = [], array $fieldOptions = []): void
    {
        $this->pageBlockTypes[$id] = ['label_key' => $labelKey, 'text_fields' => $textFields, 'template' => $template, 'data' => $data, 'field_kinds' => $fieldKinds, 'field_options' => $fieldOptions];
    }

    /**
     * A placeholder an admin can type into a text block ("[name ...]"),
     * which the extension turns into its own HTML - see Shortcodes.
     */
    public function addShortcode(string $name, string $usageKey, \Closure $render): void
    {
        $this->shortcodes[$name] = ['render' => $render, 'usage_key' => $usageKey];
    }

    /** @return array<string, array{render: \Closure, usage_key: string}> */
    public function shortcodes(): array
    {
        return $this->shortcodes;
    }

    /** @return array<string, array{label_key: string, text_fields: string[], template: string, data: ?\Closure}> */
    public function pageBlockTypes(): array
    {
        return $this->pageBlockTypes;
    }

    /**
     * A template an extension wants shown on a provider's public profile -
     * e.g. a freelancer's skills and portfolio. $data gets the raw provider
     * row and runs only when a provider page is shown.
     *
     * @param \Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function addProviderSection(string $template, \Closure $data): void
    {
        $this->providerSections[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: \Closure}> unresolved - the caller supplies the provider */
    public function providerSections(): array
    {
        return $this->providerSections;
    }

    /**
     * A template an extension wants shown on an offer's public page - e.g. a
     * bookmark star. $data gets the raw offer row and runs only when that
     * offer's page is shown.
     *
     * @param \Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function addOfferSection(string $template, \Closure $data): void
    {
        $this->offerSections[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: \Closure}> unresolved - the caller supplies the offer */
    public function offerSections(): array
    {
        return $this->offerSections;
    }

    /**
     * A template an extension wants shown on the logged-in account's own
     * dashboard - e.g. a digital card extension's status panel. $data gets
     * the account row and runs only when the dashboard is shown.
     *
     * @param \Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function addDashboardSection(string $template, \Closure $data): void
    {
        $this->dashboardSections[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: \Closure}> unresolved - the caller supplies the account */
    public function dashboardSections(): array
    {
        return $this->dashboardSections;
    }

    /**
     * A template an extension wants shown on the order form, between what
     * the offer type itself asks for and the choice of payment method -
     * e.g. a coupon code field. $data gets the offer and whatever was
     * submitted before (so a typed code survives a validation error).
     *
     * @param \Closure(array<string, mixed>, array<string, mixed>, App): array<string, mixed> $data
     */
    public function addCheckoutSection(string $template, \Closure $data): void
    {
        $this->checkoutSections[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: \Closure}> unresolved - the caller supplies the offer and the input */
    public function checkoutSections(): array
    {
        return $this->checkoutSections;
    }

    /**
     * A way for an extension to adjust an order's line items before they
     * are totalled - e.g. a coupon code's discount. Runs in registration
     * order, each getting the previous one's result. A line's unit_price
     * is unsigned: a discount must reduce it (prorated across lines), never
     * add a negative one.
     *
     * @param \Closure(array<int, array{label: string, quantity: int, unit_price: int}>, array<string, mixed>, array<string, mixed>, App): array<int, array{label: string, quantity: int, unit_price: int}> $modifier items, offer, raw POST input, app => the adjusted items
     */
    public function addOrderDiscount(\Closure $modifier): void
    {
        $this->orderDiscounts[] = $modifier;
    }

    /** @return array<int, \Closure> */
    public function orderDiscounts(): array
    {
        return $this->orderDiscounts;
    }

    /**
     * A banner an extension wants shown on every page - e.g. a cookie-consent
     * addon's own banner. The template is one of this extension's
     * ("@id/banner.twig"); a theme may override it like any other. $data
     * runs on every page view; return null if nothing is to be shown.
     *
     * @param \Closure(App): array<string, mixed>|null $data
     */
    public function addCookieBanner(string $template, ?\Closure $data = null): void
    {
        $this->cookieBanners[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: array<string, mixed>}> */
    public function cookieBanners(): array
    {
        return array_map(
            fn (array $banner) => ['template' => $banner['template'], 'data' => $banner['data'] !== null ? ($banner['data'])($this) : []],
            $this->cookieBanners
        );
    }

    /**
     * A snippet an extension wants included on every page, right before
     * </body> - e.g. a cookie-free analytics addon's own tiny beacon
     * script. Same shape and reasoning as addCookieBanner(); a separate
     * list because not everything shown on every page is a visible banner.
     *
     * @param \Closure(App): array<string, mixed>|null $data
     */
    public function addBodyScript(string $template, ?\Closure $data = null): void
    {
        $this->bodyScripts[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: array<string, mixed>}> */
    public function bodyScripts(): array
    {
        return array_map(
            fn (array $script) => ['template' => $script['template'], 'data' => $script['data'] !== null ? ($script['data'])($this) : []],
            $this->bodyScripts
        );
    }

    /**
     * A ready-made subscription plan an app suggests for itself (a
     * sensible name, features, catalogue limits) - a billing addon
     * (modulento-ext-abos) can offer it so an operator only has to set a
     * price, not design a plan from nothing. Only an app (never an addon)
     * should call this - same reasoning as suppressAccountDefault(): an
     * app's register() runs only while it is the active one, so every
     * template present at any moment already belongs to that one app,
     * with no id of its own to tag it by.
     *
     * @param list<string> $features declared feature keys (core's or this app's own via Registrar::subscriptionFeature())
     * @param array<string, int> $offerLimits offer type id => how many; a catalogue-less app (one with no OfferType of its own) leaves this empty
     */
    public function addPlanTemplate(string $id, string $labelKey, array $features, array $offerLimits, ?int $maxImagesPerOffer, bool $perSeat, int $minQuantity): void
    {
        $this->planTemplates[] = [
            'id' => $id, 'label_key' => $labelKey, 'features' => $features, 'offer_limits' => $offerLimits,
            'max_images_per_offer' => $maxImagesPerOffer, 'per_seat' => $perSeat, 'min_quantity' => $minQuantity,
        ];
    }

    /** @return array<int, array{id: string, label_key: string, features: string[], offer_limits: array<string, int>, max_images_per_offer: ?int, per_seat: bool, min_quantity: int}> */
    public function planTemplates(): array
    {
        return $this->planTemplates;
    }

    /**
     * A way for an extension to refuse a registration with its own reason -
     * e.g. an anti-spam addon rejecting a disposable email address or a
     * failed CAPTCHA answer. Runs after the core's own checks
     * (RegistrationController::register()) and before the account is
     * created; refuse by throwing a RuntimeException whose message is a
     * language key.
     *
     * @param \Closure(array<string, mixed>, App): void $check gets $_POST and the app; throws to refuse
     */
    public function addRegistrationGuard(\Closure $check): void
    {
        $this->registrationGuards[] = $check;
    }

    /** @return array<int, \Closure> */
    public function registrationGuards(): array
    {
        return $this->registrationGuards;
    }

    /**
     * A template an extension wants shown on the registration form, between
     * the password fields and the terms checkbox - e.g. a CAPTCHA. The
     * template is one of this extension's ("@id/register.twig"); a theme
     * may override it like any other. $data gets the app and runs every
     * time the form is shown (so a math CAPTCHA's answer can change on
     * each attempt); return null for nothing extra to show.
     *
     * @param \Closure(App): array<string, mixed>|null $data
     */
    public function addRegistrationSection(string $template, ?\Closure $data = null): void
    {
        $this->registrationSections[] = ['template' => $template, 'data' => $data];
    }

    /** @return array<int, array{template: string, data: array<string, mixed>}> */
    public function registrationSections(): array
    {
        return array_map(
            fn (array $section) => ['template' => $section['template'], 'data' => $section['data'] !== null ? ($section['data'])($this) : []],
            $this->registrationSections
        );
    }

    /**
     * A link an extension adds to the account area, e.g. to a profile page
     * of its own. $visible, if given, decides per request whether the link
     * is actually shown (e.g. only for an employer account, never a
     * candidate's) - true (always shown) when omitted.
     *
     * @param ?\Closure(App): bool $visible
     */
    public function addAccountLink(string $labelKey, string $path, ?\Closure $visible = null): void
    {
        $this->accountLinks[] = ['label_key' => $labelKey, 'path' => $path, 'visible' => $visible];
    }

    /** @return array<int, array{label_key: string, path: string, visible: ?\Closure}> everything registered, $visible not yet evaluated - see View's account_links() */
    public function accountLinks(): array
    {
        return $this->accountLinks;
    }

    /**
     * A link an extension adds to the dashboard's own quick-link list, next
     * to (or - together with Registrar::suppressAccountDefault() - instead
     * of) its built-in ones. Same shape and reasoning as addAccountLink().
     *
     * @param ?\Closure(App): bool $visible
     */
    public function addDashboardLink(string $labelKey, string $path, ?\Closure $visible = null): void
    {
        $this->dashboardLinks[] = ['label_key' => $labelKey, 'path' => $path, 'visible' => $visible];
    }

    /** @return array<int, array{label_key: string, path: string, visible: ?\Closure}> everything registered, $visible not yet evaluated - see View's dashboard_links() */
    public function dashboardLinks(): array
    {
        return $this->dashboardLinks;
    }

    /**
     * An app switches off one of the account area's own built-in items it
     * has no use for - e.g. the generic "orders" link when its own
     * OrderFlow is a different one entirely. Only ever meaningful while
     * that app is the active one: its register() runs only then (enabling
     * an app disables any other), so this needs no further guard at the
     * call site. Known item names: 'inbox', 'notifications', 'orders',
     * 'requests', 'browse', 'become_provider'.
     */
    public function suppressAccountDefault(string $item): void
    {
        $this->suppressedAccountDefaults[$item] = true;
    }

    public function accountDefaultHidden(string $item): bool
    {
        return isset($this->suppressedAccountDefaults[$item]);
    }

    /** Null while no Google client id/secret is configured, or the secret cannot be read any more. */
    public function googleLogin(): ?GoogleLogin
    {
        $clientId = $this->settings->get('core.social_login.google_client_id');
        $encryptedSecret = $this->settings->get('core.social_login.google_client_secret');
        if ($clientId === '' || $encryptedSecret === '') {
            return null;
        }

        $secret = $this->secrets->decrypt($encryptedSecret);

        return $secret === null ? null : new GoogleLogin($clientId, $secret, $this->url('/login/google/callback', absolute: true), $this->socialLoginHttp);
    }

    public function addPermission(string $name, string $labelKey): void
    {
        $this->permissions[$name] = $labelKey;
    }

    /** @return array<string, string> permission name => label key */
    public function permissions(): array
    {
        return $this->permissions;
    }
}
