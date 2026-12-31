<?php

declare(strict_types=1);

namespace Modulento\Core\Extension;

use Closure;
use LogicException;
use Modulento\Core\App;
use Modulento\Core\Catalogue\OfferType;
use Modulento\Core\Cookie\ConsentProvider;
use Modulento\Core\Order\OrderFlow;
use Modulento\Core\Order\PaymentMethod;
use Modulento\Core\Subscription\SubscriptionProvider;
use Modulento\Core\Support\AdminChart;
use Modulento\Core\Support\Router;

/**
 * What an extension can announce to the core. Templates (templates/),
 * language files (lang/) and migrations (migrations/) are picked up from
 * the extension folder by convention and need no call here.
 */
final class Registrar
{
    public function __construct(public readonly App $app, public readonly Manifest $manifest)
    {
    }

    /**
     * @param Closure(Router): void $define receives the router; every route
     *        states its access level (Router::PUBLIC, Router::AUTH or a
     *        permission name), login-only if omitted
     */
    public function routes(Closure $define): void
    {
        $define($this->app->router);
    }

    /** @param Closure(App): void $handler run by bin/cron.php, never by a page view */
    public function task(string $name, int $everyMinutes, Closure $handler): void
    {
        $this->app->scheduler->register($this->prefixed($name, 'Task'), $everyMinutes, $handler);
    }

    /**
     * @param class-string $eventClass
     * @param Closure(object, App): void $listener
     */
    public function listen(string $eventClass, Closure $listener): void
    {
        $app = $this->app;
        $this->app->events->listen($eventClass, static fn (object $event) => $listener($event, $app));
    }

    public function permission(string $name, string $labelKey): void
    {
        $this->app->addPermission($this->prefixed($name, 'Permission'), $labelKey);
    }

    /**
     * Permissions of this extension that an account holds for a reason of
     * the extension's own, e.g. an office in a club, on top of what its
     * roles in the administration say. Asked at most once per request for
     * the logged-in account. $rolePermissions is what the roles say ("*" for
     * all); do not ask $app->auth->can() here, this is part of its answer.
     *
     * Only names starting with the extension's id count, everything else is
     * dropped: an extension cannot hand out a permission of the core.
     *
     * @param Closure(int $accountId, string[] $rolePermissions, App $app): string[] $provider
     */
    public function permissionProvider(Closure $provider): void
    {
        $app = $this->app;
        $prefix = $this->manifest->id . '.';
        $app->auth->addPermissionProvider(static fn (int $accountId, array $rolePermissions): array => array_filter(
            $provider($accountId, $rolePermissions, $app),
            static fn (mixed $name): bool => is_string($name) && str_starts_with($name, $prefix)
        ));
    }

    /** A kind of offer this extension adds to the catalogue. Its id starts with the extension id. */
    public function offerType(OfferType $type): void
    {
        $this->prefixed($type->id(), 'Offer type');
        $this->app->offers->registerType($type);
    }

    /** How offers of one of this extension's types are ordered and carried out. */
    public function orderFlow(OrderFlow $flow): void
    {
        $this->prefixed($flow->id(), 'Order flow');
        $this->app->orders->registerFlow($flow);
    }

    /** A way to pay for orders, e.g. a payment service. */
    public function paymentMethod(PaymentMethod $method): void
    {
        $this->prefixed($method->id(), 'Payment method');
        $this->app->orders->registerPaymentMethod($method);
    }

    /**
     * How this offer type takes part in Administration → Demo data: given a
     * provider and, where one exists, a category, creates one demo offer
     * and returns its id (already published), or null if it could not.
     *
     * @param Closure(App, int, ?int): ?int $generate
     */
    public function demoOffers(string $offerTypeId, Closure $generate): void
    {
        $this->prefixed($offerTypeId, 'Offer type');
        $this->app->addDemoOfferGenerator($offerTypeId, $generate);
    }

    /** A feature the extension sells with a subscription plan; the name is a language key. */
    public function subscriptionFeature(string $key, string $labelKey): void
    {
        $this->app->subscriptions->declareFeature($key, $labelKey);
    }

    /**
     * A ready-made subscription plan this app suggests for itself - a
     * billing addon (modulento-ext-abos) can offer it so an operator only
     * sets a price, not design a plan from nothing. See
     * App::addPlanTemplate()'s own doc comment for why no further guard
     * (an app id, an "only while active" check) is needed here.
     *
     * @param list<string> $features declared feature keys - this app's own (subscriptionFeature()) or a core one (core.offer.auto_approve, core.provider.featured_badge, core.catalogue.priority_placement)
     * @param array<string, int> $offerLimits this app's own offer type id(s) => how many; leave empty for an app with no catalogue offer type of its own
     */
    public function planTemplate(string $id, string $labelKey, array $features = [], array $offerLimits = [], ?int $maxImagesPerOffer = null, bool $perSeat = false, int $minQuantity = 1): void
    {
        $this->app->addPlanTemplate($id, $labelKey, $features, $offerLimits, $maxImagesPerOffer, $perSeat, $minQuantity);
    }

    /**
     * How this extension answers every question the core (and other
     * extensions, like a feature sold through subscriptionFeature()) asks
     * Subscriptions - the other half of a billing addon (modulento-ext-abos).
     * Only one provider is ever registered; a second call replaces the first.
     */
    public function subscriptionProvider(SubscriptionProvider $provider): void
    {
        $this->app->subscriptions->registerProvider($provider);
    }

    /** @param Closure(array): void $handler every verified Stripe webhook notification, whether or not it is about a subscription */
    public function stripeWebhook(Closure $handler): void
    {
        $this->app->payments->onStripeEvent($handler);
    }

    /**
     * A template an extension wants shown on the administration's own
     * account detail page - e.g. a billing addon's plan-assignment form.
     * The template is one of this extension's ("@id/admin_account.twig");
     * a theme may override it like any other. $data gets the raw account
     * row and runs only when that page is shown.
     *
     * @param Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function adminAccountSection(string $template, Closure $data): void
    {
        $this->app->addAdminAccountSection($template, $data);
    }

    /**
     * A template an extension wants shown on the administration's own
     * provider detail page - e.g. a catalogue app's own company profile
     * (industry, logo, pitch) that the generic provider fields don't
     * cover and that would otherwise never be reviewable by an operator.
     * The template is one of this extension's ("@id/admin_provider.twig");
     * a theme may override it like any other. $data gets the raw provider
     * row and runs only when that page is shown.
     *
     * @param Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function adminProviderSection(string $template, Closure $data): void
    {
        $this->app->addAdminProviderSection($template, $data);
    }

    /** An entry in the site's main menu, e.g. "Blog". The path is one of this extension's public routes. */
    public function navigation(string $labelKey, string $path): void
    {
        $this->app->addNavigation($labelKey, $path);
    }

    /** An entry in the site's footer, e.g. a link to "FAQ". The path is one of this extension's public routes. */
    public function footerLink(string $labelKey, string $path): void
    {
        $this->app->addFooterLink($labelKey, $path);
    }

    /**
     * A part of this extension's own configuration an administrator built
     * by hand (a page, a set of blocks, whatever this extension keeps) that
     * can be exported to a file and imported again - its own, or into
     * another installation. $export returns whatever is JSON-serialisable;
     * $import gets exactly that back and applies it, the same way saving
     * it by hand already does (reuse that method - it already cleans up
     * anything handed to it).
     *
     * @param Closure(App): mixed $export
     * @param Closure(mixed, App): void $import
     */
    public function exportable(string $key, string $labelKey, Closure $export, Closure $import): void
    {
        $this->app->addExportable($this->prefixed($key, 'Exportable'), $labelKey, $export, $import);
    }

    /**
     * An optional feature of this extension, switched off and on under
     * Administration → Modules exactly like a core module - call
     * $app->modules->enabled($id) in register() itself (to decide whether
     * to add this feature's routes/menu entries/listeners at all) and
     * wherever else it matters. Only ever listed while this extension is
     * active, since nothing calls this otherwise. The id starts with the
     * extension id; $labelKey needs both "<labelKey>.name" and
     * "<labelKey>.description" in this extension's own lang files.
     */
    public function module(string $id, string $labelKey): void
    {
        $this->app->modules->register($this->prefixed($id, 'Module'), $labelKey);
    }

    /** Whether a module - this extension's own, another's, or a core one - is currently switched on. */
    public function moduleEnabled(string $id): bool
    {
        return $this->app->modules->enabled($id);
    }

    /**
     * A section on the home page, e.g. the latest posts. The template is
     * one of this extension's ("@id/home.twig"); a theme may override it
     * like any other. $data supplies its variables and runs only when the
     * home page is shown.
     *
     * @param Closure(App): array<string, mixed>|null $data
     */
    public function homeSection(string $template, ?Closure $data = null): void
    {
        $this->app->addHomeSection($template, $data);
    }

    /**
     * A new kind of block an admin can add anywhere a page is built from
     * blocks (the home page, or any other page), next to the built-in ones
     * (hero, text, categories, ...). Shows up in the "+" menu between
     * blocks, with its own fields and its own template - the block editor
     * itself needs no change for it.
     *
     * @param string $id unique, must start with this extension's id ("fields.list")
     * @param string $labelKey shown in the "+" menu and as the block's own heading
     * @param string[] $textFields plain-text fields of the block (shown as simple inputs, like "heading" on the built-in types - no picture, count or background settings)
     * @param string $template renders the block, both on the real page and live in the admin editor; receives "block" (id, type, enabled, texts: array<locale, array<field, text>>) plus whatever $data returns
     * @param Closure(App, array): array<string, mixed>|null $data anything beyond the block's own texts (e.g. a live list fetched from the database); run fresh every time the block is shown, gets the block itself (same shape as "block" above)
     * @param array<string, string> $fieldKinds what a field is besides one plain line, by its name: "html" (rich text, show it with data-html="1"), "long" (several lines), "url" (a page of this site or a secure address), "picture" (of the media library, or "placeholder" for one still to come)
     * @param array<string, Closure(App): array<string, string>> $fieldOptions fields whose value is chosen from a list instead of typed, by their name: returns value => label, run whenever the editor is shown
     */
    public function pageBlockType(string $id, string $labelKey, array $textFields, string $template, ?Closure $data = null, array $fieldKinds = [], array $fieldOptions = []): void
    {
        $unknown = array_diff($fieldKinds, \Modulento\Core\Content\HomeLayout::FIELD_KINDS);
        if ($unknown !== [] || array_diff(array_keys($fieldKinds + $fieldOptions), $textFields) !== []) {
            throw new LogicException("Page block type \"{$id}\": unknown field or kind of field.");
        }
        $this->app->addPageBlockType($this->prefixed($id, 'Page block type'), $labelKey, $textFields, $template, $data, $fieldKinds, $fieldOptions);
    }

    /**
     * A page of this extension that is built from blocks and edited in place
     * exactly like the home page: every block type, all block settings, drag and
     * drop, widgets, draft, undo, publish, preview. The extension keeps the
     * published blocks itself; the core does the rest, including the routes below
     * $editPath and the blocks' own styles.
     *
     * The page itself is a route of the extension. Its controller calls
     * $app->useDraft('ext:' . $id, $permission) first, its template includes
     * 'layout/_blocks.twig' with {page_path: $editPath, permission: $permission}.
     *
     * @param string $id this extension's id, or starting with it ("landing.page"), at most 28 characters
     * @param string $path where visitors see the page, e.g. "/landing"
     * @param string $editPath an address of its own below /admin for the editor's requests, e.g. "/admin/landing/blocks"
     * @param Closure(): array $load the published blocks as $save got them
     * @param Closure(array): void $save keeps the blocks when a draft is published
     */
    public function blockPage(string $id, string $path, string $editPath, string $permission, Closure $load, Closure $save): void
    {
        if ($id !== $this->manifest->id) {
            $this->prefixed($id, 'Block page');
        }
        if (strlen($id) > 28 || !str_starts_with($editPath, '/admin/')) {
            throw new LogicException("Block page \"{$id}\": the id is too long or the address is not below /admin.");
        }
        $this->app->addBlockPage($id, $path, $editPath, $permission, $load, $save);
        $this->routes(static fn (Router $router) => \Modulento\Core\Controller\LayoutController::routes($router, $editPath, $permission));
    }

    /**
     * A placeholder an administrator can type into a text block of the home
     * page or of any other page ("[gallery summer]"), replaced by this
     * extension's own HTML wherever that text is shown - never while the
     * text is edited, so the placeholder itself is what gets saved. Syntax:
     * "[name]", "[name:value]", "[name value]", "[name key=value key2=\"two
     * words\"]"; a bare value is argument 0, named ones are keyed by name.
     * Only these admin-written texts are scanned - never what providers or
     * visitors wrote. A name no extension registered is left as typed.
     *
     * @param string $name lowercase letters, digits, "_" and "-"; must be this extension's id or start with it followed by "_" or "-"
     * @param string $usageKey language key of a one-line usage hint shown under the text editor, e.g. "[gallery address] - an album"
     * @param Closure(App, array<int|string, string>, string): string $render gets the app, the arguments and the name; returns HTML (escape everything that came from the arguments or the database)
     */
    public function shortcode(string $name, string $usageKey, Closure $render): void
    {
        $id = $this->manifest->id;
        if (preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $name) !== 1 || ($name !== $id && !str_starts_with($name, $id . '_') && !str_starts_with($name, $id . '-'))) {
            throw new LogicException("Shortcode \"{$name}\" must be \"{$id}\" or start with \"{$id}_\" or \"{$id}-\"");
        }
        $this->app->addShortcode($name, $usageKey, $render);
    }

    /**
     * A section on a provider's public profile, e.g. a freelancer's skills
     * and portfolio. The template is one of this extension's
     * ("@id/provider.twig"); a theme may override it like any other. $data
     * gets the raw provider row and runs only when that provider's page is
     * shown; return an empty array to show nothing for a provider who has
     * not filled anything in.
     *
     * @param Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function providerSection(string $template, Closure $data): void
    {
        $this->app->addProviderSection($template, $data);
    }

    /**
     * A template an extension wants shown on an offer's public page - e.g. a
     * bookmark star. The template is one of this extension's
     * ("@id/offer.twig"); a theme may override it like any other. $data
     * gets the raw offer row and runs only when that offer's page is shown.
     *
     * @param Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function offerSection(string $template, Closure $data): void
    {
        $this->app->addOfferSection($template, $data);
    }

    /**
     * A section on the logged-in account's own dashboard (/account), e.g. a
     * digital card extension's status panel. The template is one of this
     * extension's ("@id/dashboard.twig"); a theme may override it like any
     * other. $data gets the account row and runs only when the dashboard is
     * shown; return an empty array to show nothing for an account that has
     * not used this extension's feature at all.
     *
     * @param Closure(array<string, mixed>, App): array<string, mixed> $data
     */
    public function dashboardSection(string $template, Closure $data): void
    {
        $this->app->addDashboardSection($template, $data);
    }

    /**
     * A tile on the admin dashboard (/admin), e.g. an app with no catalogue
     * of its own showing its own figures instead of the marketplace ones.
     * `$id` must start with this extension's id (same convention as
     * offerType()/pageBlockType()) and is how the operator's own
     * show/hide and reorder settings (/admin/dashboard-layout) refer to it,
     * so it must stay stable across releases. `$labelKey` names the tile in
     * that settings list. The template is one of this extension's
     * ("@id/dashboard.twig"); a theme may override it like any other.
     * `$zone` is 'main' or 'side' (the dashboard's two columns) - a tile's
     * own reordering only ever happens within its own zone. `$data` gets
     * the App and runs only when the dashboard is shown; return an empty
     * array to show nothing - e.g. a tile gated behind a permission the
     * current admin account lacks.
     *
     * @param Closure(App): array<string, mixed> $data
     */
    public function adminDashboardSection(string $id, string $labelKey, string $template, Closure $data, string $zone = 'main'): void
    {
        $this->app->adminDashboard->register($this->prefixed($id, 'Admin dashboard section'), $labelKey, $template, $data, $zone);
    }

    /**
     * A small column chart on the admin dashboard, one column per month. A
     * tile like those of adminDashboardSection(), so it can be hidden and
     * moved, but the core draws it. $data returns "months" (AdminChart::months()),
     * "series" (one or two, each with "label_key" and one value per month,
     * nothing below zero), and optionally "money" (the values are cents),
     * "path" and "link_key". An empty array, or only zeros, shows nothing.
     * As soon as an extension has a chart to show, the core's step back.
     *
     * @param Closure(App): array<string, mixed> $data
     */
    public function adminDashboardChart(string $id, string $labelKey, Closure $data): void
    {
        $this->app->adminDashboard->register(
            $this->prefixed($id, 'Admin dashboard chart'), $labelKey, '@admin/dashboard/chart.twig',
            fn (App $app): array => AdminChart::prepare($app, $labelKey, $data($app)), 'charts'
        );
    }

    /**
     * An entry in the logged-in account's own navigation, e.g. a profile
     * page the extension adds. $visible, if given, is checked on every
     * request - e.g. jobs' own "Firmenprofil" link only for an employer
     * account, never a candidate's; omitted (or null), the link always
     * shows, as before.
     *
     * @param ?Closure(App): bool $visible
     */
    public function accountLink(string $labelKey, string $path, ?Closure $visible = null): void
    {
        $this->app->addAccountLink($labelKey, $path, $visible);
    }

    /**
     * An entry in the dashboard's own quick-link list (the card at the top
     * of the account area) - same reasoning as accountLink(), a separate
     * list because the dashboard's is a shorter, curated one, not every
     * account link belongs there.
     *
     * @param ?Closure(App): bool $visible
     */
    public function dashboardLink(string $labelKey, string $path, ?Closure $visible = null): void
    {
        $this->app->addDashboardLink($labelKey, $path, $visible);
    }

    /**
     * An app switches off one of the account area's own built-in items it
     * has no use for, e.g. the generic "requests" or "orders" link. Only
     * an app (never an addon) should call this - see App::suppressAccountDefault()
     * for why no further guard is needed, and for the known item names.
     */
    public function suppressAccountDefault(string $item): void
    {
        $this->app->suppressAccountDefault($item);
    }

    /**
     * A template an extension wants shown on the order form, between what
     * the offer type itself asks for and the choice of payment method -
     * e.g. a coupon addon's code field. The template is one of this
     * extension's ("@id/checkout.twig"); a theme may override it like any
     * other. $data gets the offer and whatever was submitted before (so a
     * typed code survives a validation error).
     *
     * @param Closure(array<string, mixed>, array<string, mixed>, App): array<string, mixed> $data
     */
    public function checkoutSection(string $template, Closure $data): void
    {
        $this->app->addCheckoutSection($template, $data);
    }

    /**
     * A way to adjust an order's line items before they are totalled - e.g.
     * a coupon addon applying a discount code. Runs in registration order,
     * each getting the previous one's result; a line's unit price is
     * unsigned, so a discount must reduce it (prorated across lines) rather
     * than add a negative one - see Order\Orders::create().
     *
     * @param Closure(array<int, array{label: string, quantity: int, unit_price: int}>, array<string, mixed>, array<string, mixed>, App): array<int, array{label: string, quantity: int, unit_price: int}> $modifier items, offer, raw POST input, app => the adjusted items
     */
    public function orderDiscount(Closure $modifier): void
    {
        $this->app->addOrderDiscount($modifier);
    }

    /**
     * A category of cookie an extension may set once consent is given - e.g.
     * an anti-spam addon's external CAPTCHA. The name is a language key;
     * $descriptionKey explains in one sentence what it is for and who sets
     * it. Declaring a category costs nothing on its own: check
     * $app->consent->granted($id) before actually loading whatever needs it.
     */
    public function cookieCategory(string $id, string $labelKey, string $descriptionKey): void
    {
        $this->app->consent->declareCategory($this->prefixed($id, 'Cookie category'), $labelKey, $descriptionKey);
    }

    /**
     * How this extension answers whether a visitor has agreed to a category
     * of cookie - the other half of a cookie-consent addon
     * (modulento-ext-cookie). Only one provider is ever registered; a second
     * call replaces the first.
     */
    public function consentProvider(ConsentProvider $provider): void
    {
        $this->app->consent->registerProvider($provider);
    }

    /**
     * A banner an extension wants shown on every page - e.g. a cookie-consent
     * addon's own banner. The template is one of this extension's
     * ("@id/banner.twig"); a theme may override it like any other. $data
     * runs on every page view; return null (or omit $data) for nothing to
     * show right now.
     *
     * @param Closure(App): array<string, mixed>|null $data
     */
    public function cookieBanner(string $template, ?Closure $data = null): void
    {
        $this->app->addCookieBanner($template, $data);
    }

    /**
     * A snippet included on every page, right before </body> - e.g. a
     * cookie-free analytics addon's own tiny beacon script. The template
     * is one of this extension's ("@id/script.twig"); a theme may override
     * it like any other. $data runs on every page view; return null (or
     * omit $data) for nothing extra.
     *
     * @param ?Closure(App): array<string, mixed>|null $data
     */
    public function bodyScript(string $template, ?Closure $data = null): void
    {
        $this->app->addBodyScript($template, $data);
    }

    /**
     * A way to refuse a registration with this extension's own reason - e.g.
     * an anti-spam addon rejecting a disposable email address or a failed
     * CAPTCHA answer. Runs after the core's own checks and before the
     * account is created; refuse by throwing a RuntimeException whose
     * message is a language key - see core's RegistrationController::register().
     *
     * @param Closure(array<string, mixed>, App): void $check gets $_POST and the app; throws to refuse
     */
    public function registrationGuard(Closure $check): void
    {
        $this->app->addRegistrationGuard($check);
    }

    /**
     * A template an extension wants shown on the registration form, between
     * the password fields and the terms checkbox - e.g. a CAPTCHA question.
     * The template is one of this extension's ("@id/register.twig"); a
     * theme may override it like any other. $data gets the app and runs
     * every time the form is shown; return null (or omit $data) to show
     * nothing extra.
     *
     * @param Closure(App): array<string, mixed>|null $data
     */
    public function registrationSection(string $template, ?Closure $data = null): void
    {
        $this->app->addRegistrationSection($template, $data);
    }

    /**
     * @param string $group the section of the menu: "content", "marketplace",
     *        "moderation", "people", "system"; anything else, or nothing,
     *        puts the entry under "more"
     * @param ?string $icon the inside of an <svg> icon (e.g. "<circle .../><path .../>",
     *        the same shape core's own icons use in _icons.twig - not the
     *        <svg> element itself, the sidebar/header wrap that consistently).
     *        Left out, the entry gets the neutral default icon.
     */
    public function adminMenu(string $labelKey, string $path, string $permission, string $group = 'more', ?string $icon = null): void
    {
        $this->app->addAdminMenu($labelKey, $path, $permission, $group, $icon);
    }

    /**
     * A coloured group of cards on the page of a menu section, before the core's
     * own groups and in the order of these calls. It stays invisible until
     * adminDashboardCard() puts a menu entry into it that the account sees.
     *
     * @param string $accent one of AdminOverview::ACCENTS (blue, green,
     *        indigo, violet, orange, teal, grey); anything else is grey
     */
    public function adminDashboardGroup(string $id, string $labelKey, string $accent = 'blue'): void
    {
        $this->app->adminOverview->addGroup($this->prefixed($id, 'Dashboard group'), $labelKey, $accent);
    }

    /**
     * What the page of its section says about a menu entry. Every entry of
     * the menu has a card there anyway, with its label, icon and permission;
     * this adds to it. $path is the entry's own, as given to adminMenu();
     * an app may also place one of the core's (e.g. "/admin/accounts").
     *
     * @param string|Closure(App): ?array{label_key: string, replace?: array<string, scalar>}|null $description
     *        one short line: a language key, or a closure where it holds a figure
     * @param ?Closure(App): ?array{label_key: string, replace?: array<string, scalar>, tone?: string} $badge
     *        runs only when that page is shown; null shows no badge. Tone:
     *        neutral, info, success, warning, error
     * @param ?string $group one of this extension's adminDashboardGroup()s,
     *        or a section of the menu ("system" ...); left out, the entry
     *        stays in the section it has in the menu
     * @param ?string $labelKey a title for the card alone, where the menu's
     *        own would be ambiguous among all the others
     */
    public function adminDashboardCard(string $path, string|Closure|null $description = null, ?Closure $badge = null, ?string $group = null, ?string $labelKey = null): void
    {
        $this->app->adminOverview->addCard($path, $description, $badge, $group, $labelKey);
    }

    /**
     * A key figure on the admin dashboard, and above the cards of the
     * section $path belongs to, e.g. "142 active members". As soon as an extension has one to
     * show, the core's own general figures step back.
     *
     * @param ?string $icon the inside of an <svg>, as in adminMenu()
     * @param Closure(App): ?array{label_key: string, replace?: array<string, scalar>, value?: scalar, caption_key?: string} $data
     *        "label_key" is the whole phrase; "value" and "caption_key" give
     *        the dashboard the number large and its caption below it. It
     *        runs only when it is shown, and only for an account
     *        with $permission; null leaves the figure out
     */
    public function adminDashboardFigure(string $id, ?string $icon, string $path, string $permission, Closure $data): void
    {
        $this->app->adminOverview->addFigure($this->prefixed($id, 'Dashboard figure'), $icon, $path, $permission, $data);
    }

    /**
     * Lets the administration's search box find something of this extension,
     * e.g. members by name. Only for an account that holds $permission.
     *
     * @param Closure(string $query, App): list<array{label: string, path: string, hint?: string}> $provider
     *        $query is never empty; return a sensible number of matches only
     * @param ?string $placeholderKey the search box's own hint, where it
     *        should name what else can be found
     */
    public function adminSearch(string $labelKey, string $permission, Closure $provider, ?string $placeholderKey = null): void
    {
        $this->app->addAdminSearch($labelKey, $permission, $provider, $placeholderKey);
    }

    /**
     * Renames one of the menu's own sections, e.g. "marketplace" to
     * something that matches what this app actually calls it ("Jobbörse",
     * "Auction house"). Only for an **app** (never an addon): what "the
     * marketplace" is varies by app, the other sections do not, and
     * register() of an app only runs while it is the active one anyway -
     * no extra condition needed at the call site, the same reasoning as
     * suppressAccountDefault()'s own doc comment.
     *
     * @param string $group one of App::ADMIN_GROUPS; anything else is ignored
     */
    public function adminMenuGroupLabel(string $group, string $labelKey): void
    {
        $this->app->setAdminMenuGroupLabel($group, $labelKey);
    }

    /**
     * A pending-action count for the administration's notification bell,
     * e.g. "3 open requests" - checked fresh every time the bell is asked
     * for, only for an administrator who already has $permission.
     *
     * @param Closure(App): ?array{count: int, label_key: string, link: string} $provider
     */
    public function adminNotice(string $permission, Closure $provider): void
    {
        $this->app->addAdminNotice($permission, $provider);
    }

    /**
     * One-off offers an account may post for this type beyond what its
     * subscription plan already allows - e.g. a posting credit sold
     * without any plan (modulento-ext-jobs' pay-per-post). Added on top
     * of the plan's own number (OfferController::offerQuota()); has no
     * effect once that number is already unlimited (null).
     *
     * @param Closure(int $accountId, string $offerType, App $app): int $provider
     */
    public function additionalOfferQuota(Closure $provider): void
    {
        $this->app->addAdditionalOfferQuota($provider);
    }

    private function prefixed(string $name, string $kind): string
    {
        if (!str_starts_with($name, $this->manifest->id . '.')) {
            throw new LogicException("{$kind} \"{$name}\" must start with \"{$this->manifest->id}.\"");
        }

        return $name;
    }
}
