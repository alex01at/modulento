<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\Content\Drafts;
use Modulento\Core\App;
use Modulento\Core\Catalogue\OfferView;
use Modulento\Core\Content\Shortcodes;
use Modulento\Core\Controller\AssetController;
use Modulento\Core\Controller\DesignController;
use Modulento\Core\Provider\ProviderView;
use Twig\Environment;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Where a template name is looked up (first match wins):
 *
 *   "home.twig"          active site theme, then themes/default
 *   "@admin/x.twig"      themes/admin
 *   "@<ext id>/x.twig"   <site theme>/extensions/<ext id>/, then the
 *                        extension's own templates/ folder
 *
 * What controllers hand to templates - the globals and functions below and
 * the variables documented per template - is the contract between code and
 * themes. Templates get data, never services or database access.
 */
final class View
{
    private Environment $twig;

    /** Whether the layout just rendered has called body_scripts(). */
    private bool $bodyScriptsShown = false;

    public function __construct(private App $app)
    {
        $root = $app->config['app']['root'];
        $debug = $app->config['app']['env'] === 'dev';
        $themes = $app->themes;

        $loader = new TemplateLoader();
        foreach ($themes->siteDirs('templates') as $dir) {
            $loader->addPath($dir);
        }
        $loader->addPath($themes->adminDir('templates'), 'admin');

        foreach ($app->extensions->loaded() as $manifest) {
            foreach ($themes->siteDirs('extensions/' . $manifest->id) as $dir) {
                $loader->addPath($dir, $manifest->id);
            }
            if (is_dir($manifest->dir . '/templates')) {
                $loader->addPath($manifest->dir . '/templates', $manifest->id);
            }
        }

        $this->twig = new Environment($loader, [
            'cache' => $debug ? false : ($app->config['app']['data'] ?? $root . '/var') . '/cache/twig',
            'debug' => $debug,
            // Without this, production never re-checks whether a template
            // changed and keeps serving the compiled copy after a deploy.
            'auto_reload' => true,
            // HTML escaping for every template except "*.txt.twig" - the
            // plain-text e-mails, where "&amp;" would be wrong.
            'autoescape' => 'name',
        ]);

        $translator = $app->translator;
        $auth = $app->auth;

        $this->twig->addGlobal('flashes', Session::pullFlashes());
        $this->twig->addGlobal('account', $auth->account());
        $this->twig->addGlobal('site_name', $app->siteName());
        // The bare address of the site, for the rare tag that needs an
        // absolute URL to something that is not a page (an image).
        $this->twig->addGlobal('site_url', rtrim($app->config['app']['url'], '/'));
        $menu = array_values(array_filter($app->adminMenu(), fn (array $item) => $auth->can($item['permission'])));
        $this->twig->addGlobal('admin_menu', $menu);
        // The same entries by section, in the order of App::ADMIN_GROUPS;
        // a section the account sees nothing of is left out.
        $groups = [];
        foreach (App::ADMIN_GROUPS as $group) {
            $items = array_values(array_filter($menu, fn (array $item) => $item['group'] === $group));
            if ($items !== []) {
                $groups[] = ['id' => $group, 'label_key' => $app->adminMenuGroupLabels()[$group] ?? 'core.admin.group.' . $group, 'items' => $items];
            }
        }
        $this->twig->addGlobal('admin_menu_groups', $groups);

        $this->twig->addFunction(new TwigFunction(
            'trans',
            fn (string $key, array $replacements = []) => $translator->trans($key, $replacements)
        ));
        // The language can change while rendering (an e-mail in the
        // recipient's language), so these are functions, not fixed values.
        $this->twig->addFunction(new TwigFunction('locale', fn () => $translator->locale()));
        // "rtl" or "ltr", for `<html dir="...">` - Arabic, Hebrew, Persian, Urdu.
        $this->twig->addFunction(new TwigFunction('locale_dir', fn () => $app->locales->direction($translator->locale())));
        // The request path without its language prefix, e.g. to mark the
        // menu entry of the current page.
        $this->twig->addFunction(new TwigFunction('admin_search_placeholder', fn (): string => AdminSearch::placeholder($app)));
        // The names of the logged-in account's roles, for the administration's top bar.
        $this->twig->addFunction(new TwigFunction('account_role_names', function () use ($app, $auth): array {
            $stmt = $app->db->prepare('SELECT r.name FROM account_role ar JOIN role r ON r.id = ar.role_id WHERE ar.account_id = :id ORDER BY r.id');
            $stmt->execute(['id' => (int) ($auth->account()['id'] ?? 0)]);

            return $stmt->fetchAll(\PDO::FETCH_COLUMN);
        }));
        $this->twig->addFunction(new TwigFunction('current_path', fn () => $app->path));
        $this->twig->addFunction(new TwigFunction(
            'url',
            fn (string $path, ?string $locale = null, bool $absolute = false) => $app->url($path, $locale, $absolute)
        ));
        // The current page in every enabled language, for the language
        // menu and for <link rel="alternate" hreflang>.
        $this->twig->addFunction(new TwigFunction('locale_urls', function () use ($app): array {
            $urls = [];
            foreach ($app->locales->enabled() as $locale) {
                $urls[] = [
                    'locale' => $locale,
                    'name' => $app->locales->name($locale),
                    'url' => $app->url($app->alternatePaths[$locale] ?? $app->path, $locale),
                    'absolute_url' => $app->url($app->alternatePaths[$locale] ?? $app->path, $locale, true),
                    'current' => $locale === $app->translator->locale(),
                ];
            }

            return $urls;
        }));
        // Published pages for a menu: "header", "footer" (includes the
        // legal pages) or a role such as "terms".
        $this->twig->addFunction(new TwigFunction('page_links', function (string $where) use ($app): array {
            $links = array_map(
                fn (array $link) => ['title' => $link['title'], 'url' => $app->url($link['path']), 'role' => $link['role']],
                $app->pages->links($where, $app->translator->locale())
            );
            // The withdrawal form has to be reachable from every page. It
            // is added here rather than in a template, so a theme with a
            // layout of its own shows it without knowing about it.
            if ($where === 'footer') {
                // Where nothing can be ordered there is no contract to withdraw from.
                if ($app->offers->types() !== [] && $app->modules->enabled('withdrawal')) {
                    $links[] = ['title' => $app->translator->trans('core.withdrawal.link'), 'url' => $app->url('/withdrawal'), 'role' => 'withdrawal'];
                }
                // The report form is told which page it was opened from, so
                // the address of the content is already filled in. Not from
                // the form itself or the administration.
                $here = preg_match('#^/(report|admin|account|orders|login|register)(/|$)#', $app->path) === 1 || $app->path === '/'
                    ? ''
                    : '?url=' . rawurlencode($app->url($app->path, null, true));
                if ($app->modules->enabled('reports')) {
                    $links[] = ['title' => $app->translator->trans('core.report.link'), 'url' => $app->url('/report') . $here, 'role' => 'report'];
                }
            }

            return $links;
        }));
        // The newest public offers as cards, e.g. for the home page.
        $this->twig->addFunction(new TwigFunction('latest_offers', function (int $limit = 6) use ($app): array {
            $list = $app->offers->listPublic([], $app->translator->locale(), 1, max(1, min(48, $limit)), $app->subscriptions->accountIdsWithFeature('core.catalogue.priority_placement'));

            return OfferView::cards($list['rows'], $app);
        }));
        // The category tree in the current language; each entry carries
        // "offer_count" (a top category counts its subcategories too).
        $this->twig->addFunction(new TwigFunction('categories', function () use ($app): array {
            $counts = $app->offers->publicCountsByCategory();
            $tree = $app->categories->tree($app->translator->locale());

            foreach ($tree as &$top) {
                $top['offer_count'] = $counts[$top['id']] ?? 0;
                foreach ($top['children'] as &$child) {
                    $child['offer_count'] = $counts[$child['id']] ?? 0;
                    $top['offer_count'] += $child['offer_count'];
                }
            }

            return $tree;
        }));
        // Public providers for a showcase, best rated first.
        $this->twig->addFunction(new TwigFunction(
            'top_providers',
            fn (int $limit = 3) => ProviderView::all($app->providers->top($limit), $app)
        ));
        // Published pages opted into the home page's "pages" block
        // (Pages::teasersForHome()), as blog-style teaser cards.
        $this->twig->addFunction(new TwigFunction(
            'home_page_teasers',
            fn (int $limit = 6) => $app->pages->teasersForHome(max(1, min(12, $limit)), $app->translator->locale())
        ));
        // The logged-in account's provider profile: its status, or null
        // without one. For menus that show a provider's own pages.
        $this->twig->addFunction(new TwigFunction('provider_status', function () use ($app, $auth): ?string {
            static $status = false;
            if ($status === false) {
                $account = $auth->account();
                $status = $account !== null ? ($app->providers->findByAccount($account['id'])['status'] ?? null) : null;
            }

            return $status;
        }));
        // The logged-in account's profile picture as a path, or null: for a
        // layout that shows it next to the account's menu.
        $this->twig->addFunction(new TwigFunction('account_avatar', function () use ($app, $auth): ?string {
            $account = $auth->account();

            return $account !== null && $app->modules->enabled('avatars') ? $app->avatars->url($account['id']) : null;
        }));
        // The site's own logo (Administration → Themes), or null without
        // one: "light" for a light background, "dark" for a dark one. A
        // layout that has no dark variant uploaded falls back to "light".
        $this->twig->addFunction(new TwigFunction('site_logo', function (string $variant) use ($app): ?string {
            return $app->branding->url('logo_' . ($variant === 'dark' ? 'dark' : 'light')) ?? ($variant === 'dark' ? $app->branding->url('logo_light') : null);
        }));
        // The site's own favicon, or null for the browser's default.
        $this->twig->addFunction(new TwigFunction('site_favicon', fn () => $app->branding->url('favicon')));
        // The default description for pages that have none of their own
        // (Administration → Settings), used for <meta name="description">
        // and og:description.
        $this->twig->addFunction(new TwigFunction('meta_description', fn () => $app->settings->get('core.meta_description')));
        // "auto", "light" or "dark": what the logged-in account has chosen.
        // A layout writes a fixed choice as data-theme on <html>; "auto"
        // (every visitor) leaves the decision to the device.
        $this->twig->addFunction(new TwigFunction(
            'color_scheme',
            fn (): string => $app->preferences->colorScheme($auth->account()['id'] ?? null)
        ));
        // "sidebar" or "header": the frame of the administration that the
        // logged-in administrator chose under Profile settings. Anyone
        // without access to the administration always gets the sidebar.
        $this->twig->addFunction(new TwigFunction(
            'admin_layout',
            fn (): string => $auth->can('core.admin.access')
                ? $app->preferences->adminLayout($auth->account()['id'] ?? null)
                : 'sidebar'
        ));
        // Whether any extension adds a kind of offer. Without one there is
        // no catalogue to link to, and the site is pages, accounts and
        // whatever else the extensions bring.
        // The wording of the text editor (editor.js), as a JSON object for
        // the data-editor attribute of an HTML text field.
        $this->twig->addFunction(new TwigFunction('editor', function () use ($translator): string {
            $keys = ['toolbar', 'area', 'p', 'h2', 'h3', 'bold', 'italic', 'ul', 'ol', 'quote', 'link', 'unlink', 'html', 'link_prompt', 'format_clear', 'format_color', 'close'];
            $labels = array_combine($keys, array_map(fn (string $key) => $translator->trans('core.editor.' . $key), $keys));
            // The font buttons reuse the Design settings page's own font names, so the two never drift apart.
            foreach (array_keys(Design::FONTS) as $font) {
                $labels['font_' . $font] = $translator->trans('core.design.font.' . $font);
            }
            foreach (['sm', 'md', 'lg', 'xl'] as $size) {
                $labels['size_' . $size] = $translator->trans('core.editor.size_' . $size);
            }

            return json_encode($labels, JSON_UNESCAPED_UNICODE);
        }));
        // Whether an optional function of the core is switched on (Administration → Modules).
        $this->twig->addFunction(new TwigFunction('module', fn (string $id) => $app->modules->enabled($id)));
        // Whether the visitor may use a feature of a plan: the same answer the route gives. A visitor has none unless no addon gates it.
        $this->twig->addFunction(new TwigFunction('feature', fn (string $key) => $app->auth->account() !== null
            ? $app->subscriptions->allows((int) $app->auth->account()['id'], $key)
            : !$app->subscriptions->hasProvider()));
        // The parts of an offer's page, in the current language, enabled ones only.
        $this->twig->addFunction(new TwigFunction('offer_blocks', fn (bool $all = false): array => $app->offerLayout->view(
            $app->translator->locale(),
            $app->locales->default(),
            $all
        )));
        // The editable page this is, with the link that turns editing on, for the account that may edit it; null otherwise.
        $this->twig->addFunction(new TwigFunction('editable_page', function () use ($app, $auth): ?array {
            if ($auth->impersonator() !== null || $app->previewing) {
                return null;
            }
            $path = $app->path;
            foreach ($app->blockPages() as $page) {
                if ($path === $page['path'] && $auth->can($page['permission'])) {
                    return ['url' => $app->url($path, null) . '?edit=1', 'label' => 'core.inline.start'];
                }
            }
            if (!$auth->can('core.settings.manage')) {
                return null;
            }
            if ($path === '/') {
                return ['url' => $app->url('/', null) . '?edit=1', 'label' => 'core.inline.start'];
            }
            if (preg_match('#^/offers/[^/]+$#', $path) === 1) {
                return ['url' => $app->url($path, null) . '?edit=1', 'label' => 'core.inline.start'];
            }
            if (preg_match('#^/[^/]+$#', $path) === 1 && $app->pages->findBySlug($app->translator->locale(), substr($path, 1), $auth->can('core.pages.manage')) !== null) {
                return ['url' => $app->url($path, null) . '?edit=1', 'label' => 'core.inline.start'];
            }

            return null;
        }));
        // Whether the page is being edited in place: an administrator with the given
        // permission (by default that of the page shown as a draft, else the settings one), "?edit=1".
        $this->twig->addFunction(new TwigFunction('edit_mode', fn (?string $permission = null): bool => $auth->can($permission ?? ($app->draftScope === null ? 'core.settings.manage' : $app->layoutPermission($app->draftScope)))
            && $auth->impersonator() === null && ($_GET['edit'] ?? '') === '1'));
        // Whether a draft is shown as visitors would see it: nothing for administrators then.
        $this->twig->addFunction(new TwigFunction('preview_mode', fn (): bool => $app->previewing));
        $this->twig->addFunction(new TwigFunction('default_locale', fn (): string => $app->locales->default()));
        // Every widget that can be inserted, shipped and own, with its label.
        $this->twig->addFunction(new TwigFunction('widget_options', fn (): array => $app->widgets->all(
            fn (string $key) => $translator->trans($key),
            $app->hasMarketplace()
        )));
        // The fields a block of a page has, for the in-place editor.
        $this->twig->addFunction(new TwigFunction('block_fields', fn (string $page): array => match ($page) {
            'home', 'page' => \Modulento\Core\Content\HomeLayout::textFields($app->pageBlockTypes()),
            default => ['text' => ['heading', 'body', 'button_label', 'button_url']],
        }));
        // Every block type offered in the "+" menu, with its language key - home/page only, since the
        // offer page's own block types are fixed (just "text", see block_fields() above).
        $this->twig->addFunction(new TwigFunction('block_types', fn (string $page): array => match ($page) {
            'home', 'page' => $app->addableBlockTypes(),
            default => ['text' => 'core.offer_page.type.text'],
        }));
        // What a block's own template is included with: "block" itself, plus whatever an
        // extension's own pageBlockType() $data closure adds (e.g. a live list of offers) -
        // run fresh every time, so it is never stale behind a cached page.
        $this->twig->addFunction(new TwigFunction('block_context', function (array $block) use ($app): array {
            $registered = $app->pageBlockTypes()[$block['type']] ?? null;

            return ['block' => $block] + ($registered !== null && $registered['data'] !== null ? ($registered['data'])($app, $block) : []);
        }));
        // The pictures of the media library, for the picture of a block.
        $this->twig->addFunction(new TwigFunction('library_pictures', fn (): array => array_map(
            fn (array $row) => ['url' => \Modulento\Core\Media\Library::url($row['file']), 'title' => $row['title']],
            $app->media->list(1, 200)['rows']
        )));
        // Whom the logged-in account is signed in as on behalf of an administrator, or null.
        $this->twig->addFunction(new TwigFunction('impersonation', function () use ($auth): ?array {
            if ($auth->impersonator() === null || $auth->account() === null) {
                return null;
            }
            $account = $auth->account();

            return ['name' => ($account['display_name'] ?? '') !== '' ? $account['display_name'] : $account['email']];
        }));
        // The stylesheet of the design values, named after its content: "/design/<name>.css".
        // The name includes every block's own background/text style too (home and every
        // normal page alike, served together - see DesignController::stylesheet()), so
        // any of them changing busts the cache.
        $this->twig->addFunction(new TwigFunction('design_url', fn (): string => $app->draftScope === null ? $app->designUrl() : $app->draftDesignUrl($app->draftScope)));
        // A language the way <meta property="og:locale"> expects it ("de_DE").
        $this->twig->addFunction(new TwigFunction('og_locale', fn (string $locale): string => Locales::ogLocale($locale)));
        // The current accent colour (Administration → Design), for <meta name="theme-color">.
        $this->twig->addFunction(new TwigFunction('design_accent', fn (): string => (string) $app->design->values()['accent']));
        // The blocks of the home page, in the current language, enabled ones only.
        $this->twig->addFunction(new TwigFunction('home_blocks', fn (bool $all = false): array => self::withShortcodes($app, $app->draftView('home', $all), $all)));
        // The blocks of a content page, in the current language, enabled ones only.
        $this->twig->addFunction(new TwigFunction('page_blocks', fn (int $pageId, bool $all = false): array => self::withShortcodes($app, $app->draftView('page:' . $pageId, $all), $all)));
        // The blocks of a page behind an editing address, whatever kind of page it is (see layout/_blocks.twig).
        $this->twig->addFunction(new TwigFunction('layout_blocks', fn (string $pagePath, bool $all = false): array => ($scope = $app->layoutScope($pagePath)) === null
            ? [] : self::withShortcodes($app, $app->draftView($scope, $all), $all)));
        // The kind of a field an extension gave its block ("html", "long", "url", "picture"), or "".
        $this->twig->addFunction(new TwigFunction('block_field_kind', fn (string $type, string $field): string => $app->pageBlockTypes()[$type]['field_kinds'][$field] ?? ''));
        // What an extension offers to choose from for a field of its block (value => label), or null where it is typed.
        $this->twig->addFunction(new TwigFunction('block_field_options', fn (string $type, string $field): ?array => isset($app->pageBlockTypes()[$type]['field_options'][$field])
            ? ($app->pageBlockTypes()[$type]['field_options'][$field])($app) : null));
        // The draft behind an editing address: its version for the forms, and what the bar shows.
        // Null where changes are public at once (the offer page).
        $this->twig->addFunction(new TwigFunction('layout_draft', function (string $pagePath) use ($app): ?array {
            $scope = $app->layoutScope($pagePath);
            if ($scope === null) {
                return null;
            }
            $state = $app->drafts->state($scope);
            $account = $state['updated_by'] === null ? null : $app->accounts->findById($state['updated_by']);

            // The page's address the way the menu wants it: in the default language, without a prefix.
            $pageId = Drafts::pageId($scope);
            $slug = $pageId === null ? '' : ($app->pages->find($pageId)['translations'][$app->locales->default()]['slug'] ?? '');

            return $state + ['address' => $app->blockPages()[$scope]['path'] ?? '/' . $slug, 'updated_name' => $account === null ? '' : (string) (($account['display_name'] ?? '') ?: $account['email'])];
        }));
        // Placeholders an extension registered (Registrar::shortcode()) in a piece of admin-written HTML.
        $this->twig->addFilter(new TwigFilter('shortcodes', fn (string $html): string => Shortcodes::expand($html, $app, $app->shortcodes()), ['is_safe' => ['html']]));
        // A stored date or time the way people read it here (Administration -> Settings), see DateFormat.
        $this->twig->addFilter(new TwigFilter('local_date', fn (?string $value): string => DateFormat::date($value, $app->settings->get(DateFormat::SETTING, 'auto'), $translator->locale())));
        $this->twig->addFilter(new TwigFilter('local_datetime', fn (?string $value): string => DateFormat::dateTime($value, $app->settings->get(DateFormat::SETTING, 'auto'), $translator->locale())));
        // A time the software recorded (UTC) in this site's time zone, still as a stored value:
        // {{ message.created_at|site_time|local_datetime }}. Not for what people typed in themselves.
        $this->twig->addFilter(new TwigFilter('site_time', fn (?string $value): string => $app->localTime->fromUtc($value)));
        // One usage line per registered placeholder, for the hint under a text editor.
        $this->twig->addFunction(new TwigFunction('shortcode_hints', fn (): array => array_values(array_map(
            fn (array $code) => $translator->trans($code['usage_key']),
            $app->shortcodes()
        ))));
        // Seconds between two asks for new messages; 0 switches the asking off (Administration → Settings).
        $this->twig->addFunction(new TwigFunction('poll_seconds', fn (): int => (int) $app->settings->get('core.poll_seconds', '60')));
        $this->twig->addFunction(new TwigFunction('has_catalogue', fn () => $app->offers->types() !== []));
        // Wider than has_catalogue(): also an app without offer types whose people present themselves.
        $this->twig->addFunction(new TwigFunction('has_marketplace', fn (): bool => $app->hasMarketplace()));
        // Unlike has_catalogue() (any offer type at all), this is true only
        // once at least one registered type can actually be ordered - an
        // app like jobs has a catalogue (so a provider profile still makes
        // sense) but no OrderFlow, so account pages should not show an
        // "orders" section that can only ever stay empty.
        $this->twig->addFunction(new TwigFunction('has_order_flow', fn (): bool => $app->hasOrderFlow()));
        // Entries extensions add to the main menu, as title/url.
        $this->twig->addFunction(new TwigFunction('nav_links', fn () => array_map(
            fn (array $link) => ['title' => $app->translator->trans($link['label_key']), 'url' => $app->url($link['path']), 'path' => $link['path']],
            $app->navigation()
        )));
        // Entries the operator added to the main menu (Administration -> Menu).
        $this->twig->addFunction(new TwigFunction('custom_nav_links', fn () => array_map(
            fn (array $link) => ['title' => $link['label'], 'url' => $app->url($link['path']), 'new_tab' => $link['new_tab']],
            $app->customMenu->view($app, $app->translator->locale(), $app->locales->default())
        )));
        // The whole main menu (Administration -> Menu): catalogue/requests, extension and
        // operator entries together, in the order set there - what a theme should loop over
        // instead of has_catalogue()/module('requests')/nav_links()/custom_nav_links() on their own.
        $this->twig->addFunction(new TwigFunction('main_menu_links', fn () => array_map(
            fn (array $link) => ['title' => $link['label'], 'url' => $app->url($link['path']), 'new_tab' => $link['new_tab']],
            $app->customMenu->view($app, $app->translator->locale(), $app->locales->default())
        )));
        // Entries extensions add to the site's footer, e.g. a link to "FAQ".
        $this->twig->addFunction(new TwigFunction('footer_links', fn () => array_map(
            fn (array $link) => ['title' => $app->translator->trans($link['label_key']), 'url' => $app->url($link['path'])],
            $app->footerLinks()
        )));
        // Entries extensions add to the logged-in account's own navigation.
        $this->twig->addFunction(new TwigFunction('account_links', fn () => array_map(
            fn (array $link) => ['title' => $app->translator->trans($link['label_key']), 'url' => $app->url($link['path'])],
            array_filter($app->accountLinks(), fn (array $link) => $link['visible'] === null || ($link['visible'])($app))
        )));
        // Entries extensions add to the dashboard's own quick-link list.
        $this->twig->addFunction(new TwigFunction('dashboard_links', fn () => array_map(
            fn (array $link) => ['title' => $app->translator->trans($link['label_key']), 'url' => $app->url($link['path'])],
            array_filter($app->dashboardLinks(), fn (array $link) => $link['visible'] === null || ($link['visible'])($app))
        )));
        // Whether the active app switched off one of the account area's own built-in items - Registrar::suppressAccountDefault().
        $this->twig->addFunction(new TwigFunction('account_default_hidden', fn (string $item) => $app->accountDefaultHidden($item)));
        // Templates extensions want included on the home page.
        $this->twig->addFunction(new TwigFunction('home_sections', fn () => $app->homeSections()));
        // Banners extensions want shown on every page, e.g. a cookie-consent addon's own.
        $this->twig->addFunction(new TwigFunction('cookie_banners', fn () => $app->cookieBanners()));
        // Snippets extensions want included on every page, right before </body>.
        $this->twig->addFunction(new TwigFunction('body_scripts', function () use ($app): array {
            $this->bodyScriptsShown = true;

            return $app->bodyScripts();
        }));
        // Whether the visitor has agreed to a category of cookie an extension declared with Registrar::cookieCategory().
        $this->twig->addFunction(new TwigFunction('consent', fn (string $category) => $app->consent->granted($category)));
        $this->twig->addFunction(new TwigFunction('registration_open', fn () => $app->settings->get('core.registration', 'open') === 'open'));
        $this->twig->addFunction(new TwigFunction('locale_name', fn (string $locale) => $app->locales->name($locale)));
        $this->twig->addFunction(new TwigFunction('can', fn (string $permission) => $auth->can($permission)));
        $this->twig->addFunction(new TwigFunction('csrf_token', fn () => Csrf::token()));
        $this->twig->addFunction(new TwigFunction(
            'csrf_field',
            fn () => '<input type="hidden" name="_csrf" value="' . htmlspecialchars(Csrf::token(), ENT_QUOTES, 'UTF-8') . '">',
            ['is_safe' => ['html']]
        ));
        $this->twig->addFunction(new TwigFunction(
            'money',
            fn (int $minorUnits, string $currency = 'EUR') => Money::format($minorUnits, $currency, $translator->locale())
        ));

        // URLs of files in a theme's or an extension's assets/ folder. They
        // carry a stamp of the file, so a changed or different file is
        // fetched anew although assets are served with a long cache lifetime.
        $this->twig->addFunction(new TwigFunction(
            'theme_asset',
            fn (string $path) => self::assetUrl('/assets/theme/', $path, AssetController::locate($themes->siteDirs('assets'), $path))
        ));
        $this->twig->addFunction(new TwigFunction(
            'admin_asset',
            fn (string $path) => self::assetUrl('/assets/admin/', $path, AssetController::locate([$themes->adminDir('assets')], $path))
        ));
        $this->twig->addFunction(new TwigFunction(
            'ext_asset',
            function (string $extensionId, string $path) use ($app): string {
                $manifest = $app->extensions->loaded()[$extensionId] ?? null;
                $file = $manifest !== null ? AssetController::locate([$manifest->dir . '/assets'], $path) : null;

                return self::assetUrl('/assets/ext/' . rawurlencode($extensionId) . '/', $path, $file);
            }
        ));
    }

    public function render(string $template, array $data = []): string
    {
        $this->bodyScriptsShown = false;

        return self::withTextColours($this->withBodyScripts($this->twig->render($template, $data)));
    }

    /**
     * What extensions want before </body> (Registrar::bodyScript()), for a theme whose layout
     * does not call body_scripts() itself: an addon must not depend on every theme knowing
     * about it. Never in the administration, which has a layout of its own.
     */
    private function withBodyScripts(string $html): string
    {
        if ($this->bodyScriptsShown || str_starts_with($this->app->path . '/', '/admin/') || ($end = strripos($html, '</body>')) === false) {
            return $html;
        }
        $scripts = '';
        foreach ($this->app->bodyScripts() as $script) {
            $scripts .= $this->twig->render($script['template'], $script['data']);
        }

        return substr_replace($html, $scripts, $end, 0);
    }

    /**
     * Adds the stylesheet that makes coloured text (HtmlSanitizer keeps
     * "color: #rrggbb" on a span) show its colour: the Content-Security-Policy
     * blocks style attributes themselves. Done on the finished page, so it
     * covers every theme and extension.
     */
    public static function withTextColours(string $html): string
    {
        if (!str_contains($html, ' style="color: #') || ($head = stripos($html, '</head>')) === false
            || preg_match_all('/<span\b[^>]* style="color: #([0-9a-f]{6})"/', $html, $matches) < 1) {
            return $html;
        }
        $colours = array_slice(array_values(array_unique($matches[1])), 0, DesignController::MAX_TEXT_COLOURS);
        sort($colours);

        return substr_replace($html, '<link rel="stylesheet" href="/design/text/' . implode('-', $colours) . ".css\">\n", $head, 0);
    }

    /** @param array<string, mixed> $data */
    public function renderBlock(string $template, string $block, array $data = []): string
    {
        return $this->twig->load($template)->renderBlock($block, $data);
    }

    /**
     * The text blocks' bodies (and an extension's "html" fields) with their placeholders replaced - not while
     * the page is edited in place ($editing), where the placeholder itself
     * has to be what the editor shows and saves back.
     *
     * @param list<array<string, mixed>> $blocks
     * @return list<array<string, mixed>>
     */
    private static function withShortcodes(App $app, array $blocks, bool $editing): array
    {
        if ($editing || $app->shortcodes() === []) {
            return $blocks;
        }
        foreach ($blocks as &$block) {
            $kinds = $block['type'] === 'text' ? ['body' => 'html'] : ($app->pageBlockTypes()[$block['type']]['field_kinds'] ?? []);
            foreach (array_keys($kinds, 'html', true) as $field) {
                if (($block['texts'][$field] ?? '') !== '') {
                    $block['texts'][$field] = Shortcodes::expand($block['texts'][$field], $app, $app->shortcodes());
                }
            }
        }

        return $blocks;
    }

    private static function assetUrl(string $prefix, string $path, ?string $file): string
    {
        $url = $prefix . implode('/', array_map('rawurlencode', explode('/', $path)));

        if ($file === null) {
            return $url;
        }

        // The stamp names the file itself, not only its change time: two
        // themes have the same URL for "theme.css", and after an update
        // their files carry the same time. With the time alone, switching
        // themes would leave browsers showing the previous theme's cached
        // stylesheet.
        return $url . '?v=' . substr(md5($file . '|' . filemtime($file) . '|' . filesize($file)), 0, 12);
    }
}
