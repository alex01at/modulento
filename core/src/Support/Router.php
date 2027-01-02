<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Closure;
use Modulento\Core\App;

/**
 * Every route declares who may call it, and dispatch() enforces that
 * together with the CSRF check BEFORE the handler runs. A controller never
 * has to remember a guard of its own, and forgetting the access argument
 * yields a login-only route rather than a public one.
 */
final class Router
{
    /** Anyone, including anonymous visitors. Must be requested explicitly. */
    public const PUBLIC = 'public';
    /** Any logged-in account. The default. */
    public const AUTH = 'auth';
    /** The prefix of an access that names a feature of a subscription plan. */
    public const FEATURE = 'feature:';

    /** Lists that do not exist where nobody offers anything, see App::hasMarketplace(). A single page stays: there is one only if somebody made it. */
    private const MARKETPLACE = ['/offers', '/providers', '/requests'];

    /** What a refusal below /api/ is called when the place refusing names nothing more exact. */
    private const API_ERROR_CODES = [403 => 'forbidden', 404 => 'not_found', 413 => 'too_large'];

    /** @var array<int, array{method: string, regex: string, handler: array|Closure, access: string, csrfExempt: bool}> */
    private array $routes = [];

    public function __construct(private App $app)
    {
    }

    /**
     * @param array{0: class-string, 1: string}|Closure $handler
     * @param string $access Router::PUBLIC, Router::AUTH or a permission name
     */
    public function get(string $path, array|Closure $handler, string $access = self::AUTH): void
    {
        $this->add('GET', $path, $handler, $access, false);
    }

    /**
     * $csrfExempt should only ever be true for a non-browser endpoint that
     * can never carry a session-bound token (an external webhook that is
     * authenticated its own way).
     *
     * @param array{0: class-string, 1: string}|Closure $handler
     * @param string $access Router::PUBLIC, Router::AUTH or a permission name
     */
    public function post(string $path, array|Closure $handler, string $access = self::AUTH, bool $csrfExempt = false): void
    {
        $this->add('POST', $path, $handler, $access, $csrfExempt);
    }

    private function add(string $method, string $path, array|Closure $handler, string $access, bool $csrfExempt): void
    {
        // {name} matches one path segment, {name*} the rest of the path.
        $regex = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\*\}#', '(?P<$1>.+)', $path);
        $regex = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $regex);
        $this->routes[] = [
            'method' => $method,
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'access' => $access,
            'csrfExempt' => $csrfExempt,
        ];
    }

    public function dispatch(string $method, string $uri): void
    {
        if ($method === 'HEAD') {
            $method = 'GET';
        }

        $path = rtrim(parse_url($uri, PHP_URL_PATH) ?: '/', '/');
        if ($path === '') {
            $path = '/';
        }

        if ($this->maintenanceBlocks($path)) {
            $this->showMaintenance();
            return;
        }

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method || !preg_match($route['regex'], $path, $matches)) {
                continue;
            }

            if ($method === 'POST' && !$route['csrfExempt']
                && !Csrf::verify(is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null))) {
                $this->rejectCsrf();
                return;
            }

            if ($method === 'POST' && $this->demoBlocks($path)) {
                $this->rejectDemo();
                return;
            }

            if (!$this->allowed($route['access'], $method)) {
                return;
            }

            // Only now, not when the routes are registered: extensions decide it.
            if (in_array($path, self::MARKETPLACE, true) && !$this->app->hasMarketplace()) {
                $this->fail(404, 'core.error.not_found');
                return;
            }

            if ($this->app->site->forbids($path)) {
                $this->fail(403, 'core.site.error.main_only');
                return;
            }

            $params = array_filter($matches, fn ($key) => is_string($key), ARRAY_FILTER_USE_KEY);
            $handler = $route['handler'];

            if ($handler instanceof Closure) {
                $handler($params, $this->app);
            } else {
                [$class, $action] = $handler;
                (new $class($this->app))->$action($params);
            }
            return;
        }

        $this->fail(404, 'core.error.not_found');
    }

    private function allowed(string $access, string $method): bool
    {
        if ($access === self::PUBLIC) {
            return true;
        }

        $auth = $this->app->auth;

        if (!$auth->check()) {
            if ($method === 'GET' && !$this->isAjax()) {
                // Without the language prefix: after logging in, the
                // account's own language decides the address.
                $query = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
                Session::set('login_return_to', $this->app->path . ($query ? '?' . $query : ''));
                header('Location: ' . $this->app->url('/login'));
                return false;
            }
            $this->fail(403, 'core.error.forbidden', 'unauthenticated');
            return false;
        }

        // A feature of a subscription plan: "feature:<key>" as the access of a route.
        if (str_starts_with($access, self::FEATURE)) {
            if (!$this->app->subscriptions->allows((int) $auth->account()['id'], substr($access, strlen(self::FEATURE)))) {
                $this->fail(403, 'core.subscriptions.error.feature');
                return false;
            }

            return true;
        }

        if ($access !== self::AUTH && !$auth->can($access)) {
            $this->fail(403, 'core.error.forbidden');
            return false;
        }

        return true;
    }

    /**
     * An expired or missing token is routinely a legitimate case (a session
     * that ended in another tab) rather than an attack, so a normal form
     * gets a redirect with a message, while an AJAX request gets a bare 403
     * since there is no page to go back to.
     */
    private function rejectCsrf(): void
    {
        // A request larger than the server's post_max_size arrives with no
        // fields at all, so the token is missing too. Saying "security
        // check failed" would send people looking in the wrong place.
        $tooLarge = $_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
            && str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data');
        $messageKey = $tooLarge ? 'core.error.upload_too_large' : 'core.error.csrf';

        if ($this->isAjax()) {
            $this->fail($tooLarge ? 413 : 403, $messageKey);
            return;
        }

        Session::flash('error', $this->app->translator->trans($messageKey));
        header('Location: ' . $this->sameOriginReferer());
    }

    /**
     * An administrator put this account into demo mode: it may still look
     * at everything, but this is the one place every POST request passes
     * through, so this is where every save/change/delete is refused for
     * it - no controller has to remember a check of its own, and an
     * extension's own route is covered the same way. Logging out and
     * leaving an impersonation are not a change to anything, so a demo
     * account is never trapped in its own session.
     */
    private function demoBlocks(string $path): bool
    {
        if (in_array($path, ['/logout', '/account/stop-impersonating', '/api/v1/auth/logout', '/api/v1/auth/webview-handoff'], true)) {
            return false;
        }

        $account = $this->app->auth->account();

        return $account !== null && $account['demo_mode'];
    }

    private function rejectDemo(): void
    {
        if ($this->isAjax()) {
            $this->fail(403, 'core.demo_mode.blocked');
            return;
        }

        Session::flash('error', $this->app->translator->trans('core.demo_mode.blocked'));
        header('Location: ' . $this->sameOriginReferer());
    }

    private function sameOriginReferer(): string
    {
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $host = parse_url($referer, PHP_URL_HOST);

        if ($host === null || $host !== ($_SERVER['SERVER_NAME'] ?? null)) {
            return '/';
        }

        $query = parse_url($referer, PHP_URL_QUERY);

        // One leading slash, never two: "//host" is another site.
        return '/' . ltrim(str_replace('\\', '/', (string) parse_url($referer, PHP_URL_PATH)), '/') . ($query ? '?' . $query : '');
    }

    /**
     * Whether the caller expects a plain failure instead of a browser page: jQuery's
     * ajax() still sends X-Requested-With, but fetch() - what this core's own scripts
     * use - never does, so a request declaring it wants JSON back counts the same way.
     */
    private function isAjax(): bool
    {
        return $this->isApi()
            || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    /**
     * Blocks everything but logging in, assets, and anything that never had
     * a session to begin with (prepareRequest() answers those without
     * reading auth at all) - an administrator keeps the whole site as it
     * always was, everyone else sees the maintenance page.
     */
    private function maintenanceBlocks(string $path): bool
    {
        if ($this->app->settings->get('core.maintenance_enabled') !== '1') {
            return false;
        }
        if (preg_match('#^/(assets|cron|media|webhooks|design)/#', $path) === 1
            || in_array($path, ['/login', '/login/google', '/login/google/callback', '/logout'], true)) {
            return false;
        }

        return !$this->app->auth->can('core.admin.access');
    }

    private function showMaintenance(): void
    {
        http_response_code(503);
        header('Retry-After: 3600');

        if ($this->isApi()) {
            $this->apiError('maintenance', 'core.maintenance.title');
            return;
        }
        if ($this->isAjax()) {
            echo '503 - ' . $this->app->translator->trans('core.maintenance.title');
            return;
        }

        echo $this->app->view()->render('maintenance.twig', [
            'message' => $this->app->settings->get('core.maintenance_message'),
        ]);
    }

    private function fail(int $status, string $messageKey, ?string $code = null): void
    {
        http_response_code($status);

        if ($this->isApi()) {
            $this->apiError($code ?? self::API_ERROR_CODES[$status] ?? 'error', $messageKey);
            return;
        }
        if ($this->isAjax()) {
            echo $status . ' - ' . $this->app->translator->trans($messageKey);
            return;
        }

        echo $this->app->view()->render('error.twig', ['status' => $status, 'message_key' => $messageKey]);
    }

    /**
     * The mobile API: an app never gets a page or a redirect to the login
     * form, whatever headers it sends - a refusal is JSON in the shape of
     * every other answer below /api/.
     */
    private function isApi(): bool
    {
        return str_starts_with($this->app->path, '/api/');
    }

    private function apiError(string $code, string $messageKey): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(
            ['error' => ['code' => $code, 'message' => $this->app->translator->trans($messageKey)]],
            JSON_UNESCAPED_UNICODE
        );
    }
}
