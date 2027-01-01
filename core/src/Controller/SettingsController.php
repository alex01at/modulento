<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\App;
use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Support\DateFormat;
use Modulento\Core\Support\LocalTime;
use Modulento\Core\Support\Session;

/** Site-wide settings an administrator changes in the browser instead of in .env. */
final class SettingsController extends Controller
{
    /** The tabs of this page; every one is in the same form, so saving keeps all of them. */
    public const TABS = ['general', 'catalogue', 'languages', 'login', 'maintenance'];

    public function index(array $params): void
    {
        $app = $this->app;
        $encryptedSecret = $app->settings->get('core.social_login.google_client_secret');
        $secret = $encryptedSecret !== '' ? $app->secrets->decrypt($encryptedSecret) : null;
        $encryptedSmtpPassword = $app->settings->get('core.smtp_password');
        $smtpPassword = $encryptedSmtpPassword !== '' ? $app->secrets->decrypt($encryptedSmtpPassword) : null;

        $this->render('@admin/settings.twig', [
            'tab' => $this->tab($this->tabs()),
            'tabs' => $this->tabs(),
            'settings' => [
                'site_name' => $app->siteName(),
                'mail_from' => $app->settings->get('core.mail_from', $app->config['mail']['from']),
                'mail_transport' => $app->settings->get('core.mail_transport', 'mail'),
                'smtp_host' => $app->settings->get('core.smtp_host'),
                'smtp_port' => $app->settings->get('core.smtp_port', '587'),
                'smtp_encryption' => $app->settings->get('core.smtp_encryption', 'tls'),
                'smtp_username' => $app->settings->get('core.smtp_username'),
                // The last characters only, to show a password is set - never the value itself.
                'smtp_password_hint' => $smtpPassword !== null ? substr($smtpPassword, -4) : null,
                'registration' => $app->settings->get('core.registration', 'open'),
                'provider_approval' => $app->providers->approvalRequired() ? 'required' : 'off',
                'offer_approval' => $app->offers->approvalRequired() ? 'required' : 'off',
                'request_approval' => $app->requests->approvalRequired() ? 'required' : 'off',
                'currency' => $app->offers->currency(),
                'meta_description' => $app->settings->get('core.meta_description'),
                'date_format' => $app->settings->get(DateFormat::SETTING, 'auto'),
                'timezone' => $app->localTime->zone()->getName(),
                'poll_seconds' => (int) $app->settings->get('core.poll_seconds', '60'),
                'badge_top_rated_min_average' => $app->badges->topRatedMinAverage(),
                'badge_top_rated_min_count' => $app->badges->topRatedMinCount(),
                'badge_fast_responder_max_minutes' => $app->badges->fastResponderMaxMinutes(),
                'badge_fast_responder_min_sample' => $app->badges->fastResponderMinSample(),
                'google_client_id' => $app->settings->get('core.social_login.google_client_id'),
                // The last characters only, to show a secret is set - never the value itself.
                'google_client_secret_hint' => $secret !== null ? substr($secret, -4) : null,
                'maintenance_enabled' => $app->settings->get('core.maintenance_enabled') === '1',
                'maintenance_message' => $app->settings->get('core.maintenance_message'),
                'maintenance_background' => $app->settings->get('core.maintenance_background'),
            ],
            // This site sends through the main site's mailbox unless it enters one.
            'mail_shared' => $app->mailer->sharesOperator(),
            'date_formats' => array_diff(DateFormat::FORMATS, ['auto']),
            'timezones' => LocalTime::choices(),
            'local_now' => $app->localTime->now(),
            'available_locales' => $app->locales->available(),
            'enabled_locales' => $app->locales->enabled(),
            'default_locale' => $app->locales->default(),
        ]);
    }

    /** @return string[] the tabs that apply here: approvals and badges only where something is offered */
    private function tabs(): array
    {
        return array_values(array_diff(self::TABS, $this->app->hasMarketplace() ? [] : ['catalogue']));
    }

    public function save(array $params): void
    {
        $app = $this->app;
        $siteName = trim((string) ($_POST['site_name'] ?? ''));
        $mailFrom = trim((string) ($_POST['mail_from'] ?? ''));
        $default = (string) ($_POST['default_locale'] ?? '');
        $enabled = array_map('strval', is_array($_POST['locales'] ?? null) ? $_POST['locales'] : []);

        if ($siteName === '' || mb_strlen($siteName) > 100
            || filter_var($mailFrom, FILTER_VALIDATE_EMAIL) === false
            || !in_array($default, $app->locales->available(), true)) {
            Session::flash('error', $this->trans('core.admin.settings.invalid'));
            $this->redirect('/admin/settings?tab=' . $this->tab($this->tabs()));
            return;
        }

        $app->settings->set('core.site_name', $siteName);
        $app->settings->set('core.mail_from', $mailFrom);
        $this->saveMailTransport($app);
        $app->settings->set('core.registration', ($_POST['registration'] ?? '') === 'closed' ? 'closed' : 'open');
        // Shown on pages that have no description of their own (an offer's
        // summary, a blog post's), and used for og:description.
        $app->settings->set('core.meta_description', mb_substr(trim((string) ($_POST['meta_description'] ?? '')), 0, 300));
        $dateFormat = (string) ($_POST['date_format'] ?? '');
        if (in_array($dateFormat, DateFormat::FORMATS, true)) {
            $app->settings->set(DateFormat::SETTING, $dateFormat);
        }
        $timezone = (string) ($_POST['timezone'] ?? '');
        if (LocalTime::isValid($timezone)) {
            $app->settings->set(LocalTime::SETTING, $timezone);
        }
        // Seconds between two asks for new messages; 0 switches the asking off.
        $app->settings->set('core.poll_seconds', (string) max(0, min(3600, (int) ($_POST['poll_seconds'] ?? 0))));
        $app->locales->save($default, $enabled);

        $approvalRequired = ($_POST['provider_approval'] ?? '') !== 'off';
        if ($approvalRequired !== $app->providers->approvalRequired()) {
            // Switching approval off approves everyone who was waiting.
            foreach ($app->providers->setApprovalRequired($approvalRequired) as $providerId) {
                $provider = $app->providers->find($providerId);
                AdminProviderController::announce($app, ['status' => 'pending'] + $provider, 'approved');
            }
        }

        $offerApprovalRequired = ($_POST['offer_approval'] ?? '') !== 'off';
        if ($offerApprovalRequired !== $app->offers->approvalRequired()) {
            foreach ($app->offers->setApprovalRequired($offerApprovalRequired) as $offerId) {
                AdminCatalogueController::announce($app, ['status' => 'pending'] + $app->offers->find($offerId), 'published');
            }
        }

        if ($app->modules->enabled('requests')) {
            $requestApprovalRequired = ($_POST['request_approval'] ?? '') !== 'off';
            if ($requestApprovalRequired !== $app->requests->approvalRequired()) {
                foreach ($app->requests->setApprovalRequired($requestApprovalRequired) as $requestId) {
                    $published = $app->requests->find($requestId);
                    AdminRequestController::announce($app, ['status' => 'pending'] + $published, 'published');
                    AdminRequestController::notifySubscribers($app, $published);
                }
            }
        }

        // Three letters, as in ISO 4217. Existing offers keep the currency
        // they were created in.
        $currency = strtoupper(trim((string) ($_POST['currency'] ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $currency) === 1) {
            $app->settings->set('core.currency', $currency);
        }

        $app->settings->set('core.badge.top_rated.min_average', (string) max(1, min(5, (float) str_replace(',', '.', (string) ($_POST['badge_top_rated_min_average'] ?? '4.5')))));
        $app->settings->set('core.badge.top_rated.min_count', (string) max(1, min(1000, (int) ($_POST['badge_top_rated_min_count'] ?? 5))));
        $app->settings->set('core.badge.fast_responder.max_minutes', (string) max(1, min(100000, (int) ($_POST['badge_fast_responder_max_minutes'] ?? 120))));
        $app->settings->set('core.badge.fast_responder.min_sample', (string) max(1, min(1000, (int) ($_POST['badge_fast_responder_min_sample'] ?? 5))));

        $googleClientId = trim((string) ($_POST['google_client_id'] ?? ''));
        $app->settings->set('core.social_login.google_client_id', $googleClientId);
        // An empty secret field changes nothing (the hint on the form never
        // carries the value), so a client id can be edited without
        // re-typing a secret that is already set; typing one replaces it,
        // and clearing the id also clears the secret.
        $googleClientSecret = trim((string) ($_POST['google_client_secret'] ?? ''));
        if ($googleClientId === '') {
            $app->settings->set('core.social_login.google_client_secret', '');
        } elseif ($googleClientSecret !== '') {
            $app->settings->set('core.social_login.google_client_secret', $app->secrets->encrypt($googleClientSecret));
        }

        $app->settings->set('core.maintenance_enabled', isset($_POST['maintenance_enabled']) ? '1' : '');
        $app->settings->set('core.maintenance_message', mb_substr(trim((string) ($_POST['maintenance_message'] ?? '')), 0, 2000));
        $app->settings->set('core.maintenance_background', HomeLayout::cleanMedia((string) ($_POST['maintenance_background'] ?? '')));

        // The administrator's own language may just have been switched off,
        // or the default - and with it every address - may have changed.
        $locale = $app->locales->isEnabled($app->translator->locale()) ? $app->translator->locale() : $app->locales->default();
        $app->translator->setLocale($locale);

        Session::flash('success', $this->trans('core.admin.settings.saved'));
        $this->redirect('/admin/settings?tab=' . $this->tab($this->tabs()));
    }

    /** Sends a short test mail to the administrator's own address, with the current settings already saved above. */
    public function testMail(array $params): void
    {
        $app = $this->app;
        $to = (string) ($app->auth->account()['email'] ?? '');
        $result = $app->mailer->test($to);

        if ($result['ok']) {
            Session::flash('success', $this->trans('core.admin.settings.test_mail_sent', ['email' => $to]));
        } else {
            Session::flash('error', $result['detail'] !== ''
                ? $this->trans('core.admin.settings.test_mail_failed_detail', ['detail' => $result['detail']])
                : $this->trans('core.admin.settings.test_mail_failed'));
        }
        $this->redirect('/admin/settings?tab=' . $this->tab($this->tabs()));
    }

    /**
     * core.mail_transport is "smtp" only once a host is actually entered,
     * so an administrator who only glances at the (then empty) SMTP fields
     * while meaning to leave transport on "mail" cannot switch it by accident.
     */
    private function saveMailTransport(App $app): void
    {
        $host = trim((string) ($_POST['smtp_host'] ?? ''));
        $wantsSmtp = ($_POST['mail_transport'] ?? '') === 'smtp' && $host !== '';

        $app->settings->set('core.mail_transport', $wantsSmtp ? 'smtp' : 'mail');
        $app->settings->set('core.smtp_host', $host);
        $app->settings->set('core.smtp_port', (string) max(1, min(65535, (int) ($_POST['smtp_port'] ?? 587))));
        $encryption = (string) ($_POST['smtp_encryption'] ?? 'tls');
        $app->settings->set('core.smtp_encryption', in_array($encryption, ['none', 'tls', 'ssl'], true) ? $encryption : 'tls');
        $app->settings->set('core.smtp_username', trim((string) ($_POST['smtp_username'] ?? '')));

        // Same "empty means unchanged, unless the username was cleared" rule as the Google secret above.
        $username = trim((string) ($_POST['smtp_username'] ?? ''));
        $password = trim((string) ($_POST['smtp_password'] ?? ''));
        if ($username === '') {
            $app->settings->set('core.smtp_password', '');
        } elseif ($password !== '') {
            $app->settings->set('core.smtp_password', $app->secrets->encrypt($password));
        }
    }
}
