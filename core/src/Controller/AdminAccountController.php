<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\App;
use Modulento\Core\Account\Tokens;
use Modulento\Core\Account\AccountRemoval;
use Modulento\Core\Support\PasswordPolicy;
use Modulento\Core\Support\Session;

/** Accounts and roles as an administrator sees them. */
final class AdminAccountController extends Controller
{
    private const PER_PAGE = 50;
    private const RESET_TTL_SECONDS = 86400;

    public function index(array $params): void
    {
        $search = trim((string) ($_GET['q'] ?? ''));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $list = $this->app->accounts->list($search, $page, self::PER_PAGE);

        $this->render('@admin/accounts.twig', [
            'accounts' => $list['rows'],
            'total' => $list['total'],
            'search' => $search,
            'page' => $page,
            'pages' => max(1, (int) ceil($list['total'] / self::PER_PAGE)),
        ]);
    }

    /** A form to create an account; the person can set the password later through the e-mail, or it is set here. */
    public function createForm(array $params): void
    {
        $this->render('@admin/accounts_new.twig', [
            'locales' => $this->app->locales->enabled(),
            'default_locale' => $this->app->locales->default(),
            'min_length' => PasswordPolicy::MIN_LENGTH,
        ]);
    }

    public function create(array $params): void
    {
        $app = $this->app;
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $name = trim((string) ($_POST['display_name'] ?? ''));
        $locale = (string) ($_POST['locale'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $verified = isset($_POST['verified']);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            Session::flash('error', $this->trans('core.admin.accounts.invalid_email'));
            $this->redirect('/admin/accounts/new');
            return;
        }
        if ($app->accounts->findByEmail($email) !== null) {
            Session::flash('error', $this->trans('core.admin.accounts.exists'));
            $this->redirect('/admin/accounts/new');
            return;
        }
        $problem = $password === '' ? null : PasswordPolicy::problem($password);
        if ($problem !== null) {
            Session::flash('error', $this->trans($problem, ['min' => PasswordPolicy::MIN_LENGTH]));
            $this->redirect('/admin/accounts/new');
            return;
        }

        $locale = $app->locales->isEnabled($locale) ? $locale : $app->locales->default();
        // Without a password, nobody knows the random one: the person gets the link to set their own.
        $id = $app->accounts->create($email, $password !== '' ? $password : bin2hex(random_bytes(24)), $locale, $verified);
        $app->accounts->updateProfile($id, mb_substr($name, 0, 100) ?: null, $locale);

        if ($password === '') {
            $token = $app->tokens->create($id, Tokens::RESET_PASSWORD, self::RESET_TTL_SECONDS);
            $app->mailer->send($email, 'emails/reset_password.txt.twig', [
                'link' => $app->url('/reset-password/' . $token, $locale, true),
                'minutes' => intdiv(self::RESET_TTL_SECONDS, 60),
            ], $locale);
        }

        $app->adminLog->record($app->auth->account()['id'], 'create_account', $id, $email);
        Session::flash('success', $this->trans($password === '' ? 'core.admin.accounts.created_link' : 'core.admin.accounts.created'));
        $this->redirect('/admin/accounts/' . $id);
    }

    /**
     * Signs the administrator in as this account. Not for administrators
     * themselves, for an account of their own, or for one that is blocked.
     */
    public function impersonate(array $params): void
    {
        $app = $this->app;
        $target = $app->accounts->findById((int) $params['id']);
        $me = (int) $app->auth->account()['id'];

        if ($target === null || (int) $target['id'] === $me || $target['status'] !== 'active' || $app->auth->accountCan((int) $target['id'], 'core.admin.access')
            || !$app->auth->covers($app->auth->permissionsOf((int) $target['id']))) {
            Session::flash('error', $this->trans('core.admin.accounts.impersonate_refused'));
            $this->redirect($target === null ? '/admin/accounts' : '/admin/accounts/' . $target['id']);
            return;
        }

        $app->auth->impersonate((int) $target['id'], $me);
        $app->adminLog->record($me, 'impersonate', (int) $target['id'], $target['email']);
        Session::flash('success', $this->trans('core.admin.accounts.impersonating', ['name' => $target['display_name'] ?: $target['email']]));
        $this->redirect('/account');
    }

    public function show(array $params): void
    {
        $account = $this->app->accounts->findById((int) $params['id']);
        if ($account === null) {
            $this->redirect('/admin/accounts');
            return;
        }

        unset($account['password_hash']);

        $this->render('@admin/account.twig', [
            'target' => $account,
            'roles' => array_values($this->app->roles->all()),
            'role_ids' => $this->app->roles->idsOfAccount((int) $account['id']),
            'provider' => $this->app->providers->findByAccount((int) $account['id']),
            'is_self' => (int) $account['id'] === $this->app->auth->account()['id'],
            'is_last_admin' => $this->app->accounts->isLastAdmin((int) $account['id']),
            'can_impersonate' => $this->app->auth->can('core.accounts.impersonate') && (int) $account['id'] !== $this->app->auth->account()['id'],
            'activity' => $this->app->adminLog->forTarget((int) $account['id']),
            'identity_documents' => $this->app->identityVerification->documents((int) $account['id']),
            // Templates extensions want shown on this account's admin detail page, e.g. a billing addon's plan assignment.
            'extension_blocks' => array_map(
                fn (array $section) => ['template' => $section['template'], 'data' => ($section['data'])($account, $this->app)],
                $this->app->adminAccountSections()
            ),
        ]);
    }

    public function block(array $params): void
    {
        $account = $this->target($params);
        if ($account === null) {
            return;
        }

        $note = trim((string) ($_POST['note'] ?? ''));
        if ($note === '') {
            $this->back($account, 'error', 'core.admin.accounts.error.note');
            return;
        }

        $this->app->accounts->setStatus((int) $account['id'], 'blocked', $note);
        // A blocked account is refused anyway; deleting keeps its devices
        // from logging in again by themselves once it is unblocked.
        $this->app->loginTokens->revokeAll((int) $account['id']);
        $this->app->apiTokens->revokeAll((int) $account['id']);
        $this->app->mailer->send($account['email'], 'emails/account_blocked.txt.twig', ['note' => $note], $this->localeOf($account));
        $this->back($account, 'success', 'core.admin.accounts.blocked');
    }

    public function unblock(array $params): void
    {
        $account = $this->manageable($params);
        if ($account === null) {
            return;
        }

        $this->app->accounts->setStatus((int) $account['id'], 'active', null);
        $this->back($account, 'success', 'core.admin.accounts.unblocked');
    }

    /**
     * Never on the administrator's own account or the last one that may do
     * everything, same as target() - demo mode is enforced on every POST
     * request, so turning it off again would itself be refused.
     */
    public function enableDemoMode(array $params): void
    {
        $account = $this->target($params);
        if ($account === null) {
            return;
        }

        $this->app->accounts->setDemoMode((int) $account['id'], true);
        $this->back($account, 'success', 'core.admin.accounts.demo_mode.enabled');
    }

    public function disableDemoMode(array $params): void
    {
        $account = $this->manageable($params);
        if ($account === null) {
            return;
        }

        $this->app->accounts->setDemoMode((int) $account['id'], false);
        $this->back($account, 'success', 'core.admin.accounts.demo_mode.disabled');
    }

    public function verify(array $params): void
    {
        $account = $this->manageable($params);
        if ($account === null) {
            return;
        }

        $this->app->accounts->markVerified((int) $account['id']);
        $this->app->tokens->revoke((int) $account['id'], Tokens::VERIFY_EMAIL);
        $this->back($account, 'success', 'core.admin.accounts.verified');
    }

    public function identityFile(array $params): void
    {
        $file = $this->app->identityVerification->find((int) $params['id'], (int) $params['file']);
        if ($file === null) {
            $this->notFound();
            return;
        }

        OrderController::sendFile($file);
    }

    public function decideIdentity(array $params): void
    {
        $account = $this->manageable($params);
        if ($account === null) {
            return;
        }

        $decision = (string) ($_POST['decision'] ?? '');
        $status = $decision === 'verify' ? 'verified' : ($decision === 'reject' ? 'rejected' : null);
        $note = trim((string) ($_POST['note'] ?? ''));

        if ($status === null || ($status === 'rejected' && $note === '')) {
            $this->back($account, 'error', 'core.admin.accounts.identity.error.decision');
            return;
        }

        $this->app->identityVerification->setStatus((int) $account['id'], $status, $note, (int) $this->app->auth->account()['id']);
        $locale = $this->localeOf($account);
        $this->app->mailer->send(
            $account['email'],
            $status === 'verified' ? 'emails/identity_verified.txt.twig' : 'emails/identity_rejected.txt.twig',
            ['note' => $note !== '' ? $note : null],
            $locale
        );

        $this->back($account, 'success', $status === 'verified' ? 'core.admin.accounts.identity.verified' : 'core.admin.accounts.identity.rejected');
    }

    /** An administrator never sets or sees a password; the owner gets a link to choose one. */
    public function sendReset(array $params): void
    {
        $account = $this->manageable($params);
        if ($account === null) {
            return;
        }

        $locale = $this->localeOf($account);
        $token = $this->app->tokens->create((int) $account['id'], Tokens::RESET_PASSWORD, self::RESET_TTL_SECONDS);
        $this->app->mailer->send($account['email'], 'emails/reset_password.txt.twig', [
            'link' => $this->app->url('/reset-password/' . $token, $locale, true),
            'minutes' => intdiv(self::RESET_TTL_SECONDS, 60),
        ], $locale);

        $this->back($account, 'success', 'core.admin.accounts.reset_sent');
    }

    /** Needs the right to manage roles as well: handing out roles is handing out permissions. */
    public function setRoles(array $params): void
    {
        $account = $this->manageable($params);
        if ($account === null) {
            return;
        }

        $roleIds = array_map('intval', is_array($_POST['roles'] ?? null) ? $_POST['roles'] : []);
        $adminRoleId = $this->app->roles->adminRoleId();

        if ($this->app->accounts->isLastAdmin((int) $account['id']) && !in_array($adminRoleId, $roleIds, true)) {
            $this->back($account, 'error', 'core.admin.accounts.error.last_admin');
            return;
        }

        // Nobody hands out, or takes away, more than they may do themselves.
        $roles = $this->app->roles->all();
        $current = $this->app->roles->idsOfAccount((int) $account['id']);
        foreach (array_merge(array_diff($roleIds, $current), array_diff($current, $roleIds)) as $roleId) {
            if (isset($roles[$roleId]) && !$this->app->auth->covers($roles[$roleId]['permissions'])) {
                $this->back($account, 'error', 'core.admin.roles.error.beyond_own');
                return;
            }
        }

        $this->app->roles->setForAccount((int) $account['id'], $roleIds);
        $this->back($account, 'success', 'core.admin.accounts.roles_saved');
    }

    public function delete(array $params): void
    {
        $account = $this->target($params);
        if ($account === null) {
            return;
        }

        $provider = $this->app->providers->findByAccount((int) $account['id']);
        if ($this->app->orders->hasOpen((int) $account['id'], $provider !== null ? (int) $provider['id'] : null)) {
            $this->back($account, 'error', 'core.account.delete.open_orders');
            return;
        }

        AccountRemoval::run($this->app, (int) $account['id'], $account['email']);

        Session::flash('success', $this->trans('core.admin.accounts.deleted', ['email' => $account['email']]));
        $this->redirect('/admin/accounts');
    }

    /**
     * The account an irreversible or locking action is aimed at - never
     * the administrator's own account and never the last one that may do
     * everything, so nobody locks the site's owner out by a slip.
     */
    private function target(array $params): ?array
    {
        $account = $this->manageable($params);
        if ($account === null) {
            return null;
        }

        if ((int) $account['id'] === $this->app->auth->account()['id'] || $this->app->accounts->isLastAdmin((int) $account['id'])) {
            $this->back($account, 'error', 'core.admin.accounts.error.protected');
            return null;
        }

        return $account;
    }

    /**
     * The account, unless it may do something the logged-in administrator
     * may not: staff with fewer rights never act against staff with more.
     */
    private function manageable(array $params): ?array
    {
        $account = $this->app->accounts->findById((int) $params['id']);
        if ($account === null) {
            $this->redirect('/admin/accounts');
            return null;
        }
        if (!$this->app->auth->covers($this->app->auth->permissionsOf((int) $account['id']))) {
            $this->back($account, 'error', 'core.admin.accounts.error.more_rights');
            return null;
        }

        return $account;
    }

    private function localeOf(array $account): string
    {
        return $this->app->locales->isEnabled($account['locale']) ? $account['locale'] : $this->app->locales->default();
    }

    private function back(array $account, string $type, string $messageKey): void
    {
        Session::flash($type, $this->trans($messageKey));
        $this->redirect('/admin/accounts/' . $account['id']);
    }

    private function notFound(): void
    {
        http_response_code(404);
        $this->render('error.twig', ['status' => 404, 'message_key' => 'core.error.not_found']);
    }

    // --- Roles ---------------------------------------------------------

    public function roles(array $params): void
    {
        $this->render('@admin/roles.twig', ['roles' => array_values($this->app->roles->all())]);
    }

    /**
     * Starting points for a new role: name key and the permissions it gets,
     * as far as they exist here (a module or extension may be missing).
     */
    private const PRESETS = [
        'editor' => ['core.admin.access', 'core.pages.manage', 'core.media.manage', 'core.categories.manage', 'blog.posts.manage'],
        'moderator' => ['core.admin.access', 'core.reviews.manage', 'core.reports.manage', 'core.offers.manage', 'core.providers.manage'],
        'support' => ['core.admin.access', 'core.orders.manage', 'core.accounts.manage'],
    ];

    public function editRole(array $params): void
    {
        $role = isset($params['id']) ? $this->app->roles->find((int) $params['id']) : null;
        if (isset($params['id']) && ($role === null || $role['name'] === 'admin')) {
            $this->redirect('/admin/roles');
            return;
        }

        $preset = is_string($_GET['preset'] ?? null) ? $_GET['preset'] : '';
        if ($role === null && isset(self::PRESETS[$preset])) {
            $role = [
                'id' => null,
                'name' => $this->trans('core.admin.roles.preset.' . $preset),
                'permissions' => array_values(array_intersect(self::PRESETS[$preset], array_keys($this->app->permissions()))),
            ];
        }

        $this->renderRole($role, null);
    }

    public function saveRole(array $params): void
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $name = (string) ($_POST['name'] ?? '');
        $permissions = array_map('strval', is_array($_POST['permissions'] ?? null) ? $_POST['permissions'] : []);

        $existing = $id !== null ? ($this->app->roles->find($id)['permissions'] ?? []) : [];
        $problem = !$this->app->auth->covers(array_merge($existing, array_intersect($permissions, array_keys($this->app->permissions()))))
            ? 'core.admin.roles.error.beyond_own'
            : $this->app->roles->save($id, $name, $permissions, array_keys($this->app->permissions()));

        if ($problem !== null) {
            $this->renderRole(['id' => $id, 'name' => $name, 'permissions' => $permissions], $this->trans($problem));
            return;
        }

        Session::flash('success', $this->trans('core.admin.roles.saved'));
        $this->redirect('/admin/roles');
    }

    public function deleteRole(array $params): void
    {
        $role = $this->app->roles->find((int) $params['id']);
        if ($role !== null && !$this->app->auth->covers($role['permissions'])) {
            Session::flash('error', $this->trans('core.admin.roles.error.beyond_own'));
        } elseif ($this->app->roles->delete((int) $params['id'])) {
            Session::flash('success', $this->trans('core.admin.roles.deleted'));
        }

        $this->redirect('/admin/roles');
    }

    private function renderRole(?array $role, ?string $error): void
    {
        $app = $this->app;

        // A permission belongs to the section of the menu entry it opens;
        // "open the administration" comes first, the rest goes to "more".
        $groupOf = [];
        foreach ($app->adminMenu() as $item) {
            $groupOf[$item['permission']] ??= $item['group'];
        }
        $groups = [];
        foreach (['general', ...App::ADMIN_GROUPS] as $group) {
            $groups[$group] = ['id' => $group, 'label_key' => $group === 'general' ? 'core.admin.roles.general' : 'core.admin.group.' . $group, 'permissions' => []];
        }
        foreach ($app->permissions() as $name => $labelKey) {
            $group = $name === 'core.admin.access' ? 'general' : ($groupOf[$name] ?? 'more');
            // An explanation is optional: "<label key>.hint" where it exists.
            $hint = $this->trans($labelKey . '.hint');
            $groups[$group]['permissions'][] = ['name' => $name, 'label_key' => $labelKey, 'hint' => $hint !== $labelKey . '.hint' ? $hint : null];
        }

        $this->render('@admin/role_edit.twig', [
            'role' => $role,
            'error' => $error,
            'groups' => array_values(array_filter($groups, fn (array $group) => $group['permissions'] !== [])),
            'presets' => $role === null || $role['id'] === null ? array_keys(self::PRESETS) : [],
        ]);
    }
}
