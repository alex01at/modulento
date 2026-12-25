<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Account\Credentials;
use Modulento\Core\Account\Tokens;
use Modulento\Core\App;
use Modulento\Core\Event\AccountLoggedIn;
use Modulento\Core\Support\RateLimiter;
use Modulento\Core\Support\Session;

final class AuthController extends Controller
{
    public const VERIFY_TTL_SECONDS = 172800;

    public function showLogin(array $params): void
    {
        if ($this->app->auth->check()) {
            $this->redirect('/');
            return;
        }

        $this->render('auth/login.twig', [
            'can_resend_verification' => Session::get('unverified_account_id') !== null,
            'google_login_enabled' => $this->app->googleLogin() !== null,
        ]);
    }

    public function login(array $params): void
    {
        $email = strtolower(trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : ''));
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        $result = Credentials::verify($this->app, $email, $password);
        if (!$result['ok']) {
            if ($result['error_key'] === 'core.login.unverified') {
                Session::set('unverified_account_id', (int) $result['account']['id']);
            }
            Session::flash('error', $this->trans($result['error_key']));
            $this->redirect('/login');
            return;
        }
        $account = $result['account'];

        $this->finishLogin($account, isset($_POST['remember']));
    }

    /**
     * Starts the redirect to Google, with a one-time state kept in the
     * session against a forged callback. Nothing happens without a
     * configured client - the login page shows no Google button then.
     */
    public function googleStart(array $params): void
    {
        $google = $this->app->googleLogin();
        if ($google === null) {
            $this->redirect('/login');
            return;
        }

        $state = bin2hex(random_bytes(16));
        Session::set('google_login_state', $state);
        header('Location: ' . $google->authUrl($state));
    }

    public function googleCallback(array $params): void
    {
        $google = $this->app->googleLogin();
        $state = Session::get('google_login_state');
        Session::remove('google_login_state');

        $code = is_string($_GET['code'] ?? null) ? $_GET['code'] : null;
        $sentState = is_string($_GET['state'] ?? null) ? $_GET['state'] : null;
        if ($google === null || $code === null || $state === null || $sentState === null || !hash_equals($state, $sentState)) {
            Session::flash('error', $this->trans('core.login.google_failed'));
            $this->redirect('/login');
            return;
        }

        $identity = $google->exchange($code);
        if ($identity === null) {
            Session::flash('error', $this->trans('core.login.google_failed'));
            $this->redirect('/login');
            return;
        }

        $account = $this->accountForGoogleIdentity($identity);
        if ($account === null || $account['status'] !== 'active') {
            Session::flash('error', $this->trans('core.login.google_failed'));
            $this->redirect('/login');
            return;
        }

        $this->finishLogin($account, false);
    }

    /**
     * The account a Google identity belongs to: already linked, else -
     * only while Google itself says the address is verified, never
     * otherwise - a matching address (linked on the spot) or a brand new,
     * already-verified account. A Google sign-in never asks for a
     * password, so an address Google will not vouch for signs in nowhere.
     */
    private function accountForGoogleIdentity(array $identity): ?array
    {
        $app = $this->app;
        $linkedId = $app->accountIdentities->findAccountId('google', $identity['subject']);
        if ($linkedId !== null) {
            return $app->accounts->findById($linkedId);
        }
        if (!$identity['email_verified']) {
            return null;
        }

        $existing = $app->accounts->findByEmail($identity['email']);
        if ($existing !== null) {
            if ($existing['email_verified_at'] === null) {
                // Opened by someone who never showed that the address is
                // theirs: their password must not stay valid.
                $app->accounts->setPassword((int) $existing['id'], bin2hex(random_bytes(32)));
                $app->tokens->revoke((int) $existing['id'], Tokens::VERIFY_EMAIL);
                $app->loginTokens->revokeAll((int) $existing['id']);
                $app->accounts->markVerified((int) $existing['id']);
            }
            $app->accountIdentities->link((int) $existing['id'], 'google', $identity['subject']);

            return $existing;
        }

        $accountId = $app->accounts->create($identity['email'], bin2hex(random_bytes(32)), $app->translator->locale(), true);
        $app->accountIdentities->link($accountId, 'google', $identity['subject']);

        return $app->accounts->findById($accountId);
    }

    /** What every successful sign-in does, whatever got it there. */
    private function finishLogin(array $account, bool $remember): void
    {
        $returnTo = (string) Session::get('login_return_to', '/');
        $this->app->auth->login((int) $account['id']);
        // Whatever this browser was remembered as before, the box decides
        // anew - also when someone else logs in on it.
        $this->app->loginTokens->forget();
        if ($remember && $this->app->modules->enabled('remember_login')) {
            $this->app->loginTokens->issue((int) $account['id']);
        }
        Session::remove('login_return_to');
        Session::remove('unverified_account_id');
        $this->app->events->dispatch(new AccountLoggedIn((int) $account['id']));

        // Only a local path - never a full or protocol-relative URL.
        $isLocalPath = str_starts_with($returnTo, '/') && !str_starts_with($returnTo, '//') && !str_contains($returnTo, '\\');
        // From here on the account's own language, whatever language the
        // login page was opened in.
        $locale = $this->app->locales->isEnabled($account['locale']) ? $account['locale'] : null;
        $this->redirect($isLocalPath ? $returnTo : '/', $locale);
    }

    public function logout(array $params): void
    {
        // Before the session ends: otherwise the cookie would log this
        // device in again with the very next request.
        $this->app->loginTokens->forget();
        $this->app->auth->logout();
        $this->redirect('/');
    }

    /**
     * Opening the link only shows a button. Mail scanners and link previews
     * open links too, and must not confirm an address nobody has looked at.
     */
    public function showVerifyEmail(array $params): void
    {
        if ($this->app->tokens->find($params['token'], Tokens::VERIFY_EMAIL) === null) {
            Session::flash('error', $this->trans('core.verify.invalid'));
            $this->redirect('/login');
            return;
        }

        $this->render('auth/verify.twig', ['token' => $params['token']]);
    }

    public function verifyEmail(array $params): void
    {
        $data = $this->app->tokens->consume($params['token'], Tokens::VERIFY_EMAIL);

        if ($data === null) {
            Session::flash('error', $this->trans('core.verify.invalid'));
        } else {
            $this->app->accounts->markVerified($data['account_id']);
            Session::remove('unverified_account_id');
            Session::flash('success', $this->trans('core.verify.done'));
        }

        $this->redirect('/login');
    }

    /** For someone who just tried to log in with the right password but an unconfirmed address. */
    public function resendVerification(array $params): void
    {
        $accountId = Session::get('unverified_account_id');
        $account = $accountId !== null ? $this->app->accounts->findById((int) $accountId) : null;

        if ($account !== null && $account['email_verified_at'] === null
            && !(new RateLimiter($this->app->db))->hit('verify-resend', $account['email'], 3, 3600)) {
            self::sendVerification($this->app, (int) $account['id'], $account['email']);
        }

        Session::flash('success', $this->trans('core.verify.sent'));
        $this->redirect('/login');
    }

    public static function sendVerification(App $app, int $accountId, string $email): void
    {
        $token = $app->tokens->create($accountId, Tokens::VERIFY_EMAIL, self::VERIFY_TTL_SECONDS);

        $app->mailer->send($email, 'emails/verify_email.txt.twig', [
            'link' => $app->url('/verify-email/' . $token, absolute: true),
            'hours' => intdiv(self::VERIFY_TTL_SECONDS, 3600),
        ]);
    }
}
