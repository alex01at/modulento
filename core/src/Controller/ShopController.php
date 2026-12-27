<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Site\SiteUpdates;
use Modulento\Core\Support\CurlHttpClient;
use Modulento\Core\Support\LicenseServerClient;
use Modulento\Core\Support\Migrator;
use Modulento\Core\Support\Session;
use Modulento\Core\Support\ShopCatalog;
use Modulento\Core\Support\UpdateException;
use RuntimeException;

/**
 * Administration -> Shop: browse what the configured license server
 * sells, and buy a product straight from here through Stripe Checkout -
 * the license it produces is entered under Administration -> Extensions
 * and themes automatically, no copy-pasting a key.
 *
 * A master license (one key, valid for every product the license server
 * sells, not just one - see License\LicenseKeys::saveMaster()) skips
 * Stripe entirely: install() below copies it under the specific product
 * id being installed and runs the ordinary "license:<id>" install flow,
 * exactly as if that key had been entered by hand under Administration ->
 * Extensions and themes first.
 */
final class ShopController extends Controller
{
    private const STARTED = 'core.shop.started_purchases';

    /** Fingerprint of the master license the license server has confirmed as one. */
    private const MASTER_CHECKED = 'core.shop.master_checked';

    public function index(array $params): void
    {
        $app = $this->app;
        $catalog = $this->catalog();

        $purchase = null;
        $reference = (string) ($_GET['purchase'] ?? '');
        if ($reference !== '') {
            // Only a purchase that was started here: a link with someone
            // else's reference must not replace a stored license key.
            $status = in_array($reference, $this->startedPurchases(), true)
                ? $catalog->checkStatus($reference)
                : ['status' => 'not_found', 'product' => null, 'license_key' => null];
            if ($status['status'] === 'completed' && $status['license_key'] !== null && $status['product'] !== null) {
                $app->licenseKeys->save($status['product'], $status['license_key']);
            }
            $purchase = $status + ['reference' => $reference, 'installable' => $status['product'] !== null && !$this->isInstalled($status['product'])];
        }

        $masterRefused = $this->dropFalseMaster();
        $masterKey = $app->licenseKeys->findMaster();

        $this->render('@admin/shop.twig', [
            'enabled' => (string) ($app->config['update']['license_server'] ?? '') !== '',
            'products' => array_values(array_filter($catalog->fetch(), fn (array $product): bool => !$this->isInstalled($product['id']))),
            'purchase' => $purchase,
            'coupon_product' => is_string($_GET['coupon'] ?? null) ? $_GET['coupon'] : '',
            'master_license' => $masterKey !== null ? '••••' . substr($masterKey, -4) : null,
            'master_refused' => $masterRefused,
            // Bought or entered by hand: to be installed, not bought once more.
            'licensed' => array_column($app->licenseKeys->usable(), 'id'),
        ]);
    }

    /**
     * Stores (or replaces) the master license key, once the license server
     * has confirmed that it is one: a key for a single product would show
     * "Install" for everything and then fail for all but that one. No product id of its own, see License\LicenseKeys::saveMaster().
     */
    public function saveMasterLicense(array $params): void
    {
        $key = trim((string) ($_POST['license_key'] ?? ''));
        if ($key === '') {
            Session::flash('error', $this->trans('core.license.error.invalid'));
        } elseif (($answer = $this->checkMaster($key)) !== 'ok') {
            Session::flash('error', $this->trans('core.admin.shop.error.master.' . $answer));
        } else {
            $this->app->licenseKeys->saveMaster($key);
            $this->app->settings->set(self::MASTER_CHECKED, hash('sha256', $key));
            Session::flash('success', $this->trans('core.admin.shop.master_saved'));
        }

        $this->redirect('/admin/shop');
    }

    /**
     * A master license stored before keys were checked on entry: asks once,
     * and takes it out if it is none. Any other answer leaves it alone.
     *
     * @return string|null the removed key, masked
     */
    private function dropFalseMaster(): ?string
    {
        $key = $this->app->licenseKeys->findMaster();
        if ($key === null || hash_equals($this->app->settings->get(self::MASTER_CHECKED), hash('sha256', $key))) {
            return null;
        }
        $answer = $this->checkMaster($key);
        if ($answer === 'ok') {
            $this->app->settings->set(self::MASTER_CHECKED, hash('sha256', $key));
        }
        if ($answer !== 'not_master') {
            return null;
        }
        $this->app->licenseKeys->removeMaster();

        return '••••' . substr($key, -4);
    }

    private function checkMaster(#[\SensitiveParameter] string $key): string
    {
        $app = $this->app;
        $server = (string) ($app->config['update']['license_server'] ?? '');
        if ($server === '') {
            return 'unreachable';
        }

        // The same domain as in App: a different spelling would count as a move.
        return (new LicenseServerClient(
            $app->config['update']['license_http'] ?? new CurlHttpClient(),
            $server,
            (string) ($app->config['app']['url'] ?? ''),
            $app->licenseKeys
        ))->checkMaster($key);
    }

    public function removeMasterLicense(array $params): void
    {
        $this->app->licenseKeys->removeMaster();
        Session::flash('success', $this->trans('core.admin.shop.master_removed'));
        $this->redirect('/admin/shop');
    }

    /**
     * Installs a product without Stripe. A free one comes from its own
     * repository and needs no key at all. Any other needs its
     * own key, as a purchase leaves it, or the master license: that one is
     * copied under this product's own id (so it shows up and keeps working
     * under Administration -> Extensions and themes exactly like one
     * entered by hand). Installs "license:<id>" the same way
     * PackageController::install() does. If that fails, the product keeps
     * the key it had before, unless the server says it is not one for it.
     */
    public function install(array $params): void
    {
        $app = $this->app;
        $productId = $params['product'];

        if ($this->isInstalled($productId)) {
            Session::flash('error', $this->trans('core.admin.shop.error.already_installed'));
            $this->redirect('/admin/shop');
            return;
        }

        $previousKey = $app->licenseKeys->find($productId);
        $repo = $this->catalog()->freeRepo($productId);
        if ($repo === null) {
            $masterKey = $app->licenseKeys->findMaster();
            if ($masterKey === null && $previousKey === null) {
                Session::flash('error', $this->trans('core.admin.shop.error.no_master'));
                $this->redirect('/admin/shop');
                return;
            }
            if ($masterKey !== null) {
                $app->licenseKeys->save($productId, $masterKey);
            }
            $repo = 'license:' . $productId;
        }

        @set_time_limit(0);
        $next = '/admin/shop';
        try {
            $result = $app->packages->install($repo);
            if ($result['kind'] === 'extension') {
                Migrator::runAll($app->db, $app->config['app']['root']);
                $next = SiteUpdates::pageAfterInstall($this->app, $next);
            }
            Session::flash('success', $this->trans('core.package.installed.' . $result['kind'], ['id' => $result['id'], 'version' => $result['version']]));
        } catch (UpdateException $e) {
            if (str_starts_with($repo, 'license:') && !$this->isInstalled($productId)) {
                // A key of another product would keep "Buy" away for good.
                $useless = $masterKey === null && $e->messageKey === 'core.update.error.license_unknown';
                $previousKey !== null && !$useless ? $app->licenseKeys->save($productId, $previousKey) : $app->licenseKeys->remove($productId);
            }
            Session::flash('error', $this->trans(($useless ?? false) ? 'core.admin.shop.error.key_removed' : $e->messageKey, $e->params));
        }

        $this->redirect($next);
    }

    /** Whether a catalog product is already installed. */
    private function isInstalled(string $productId): bool
    {
        return $this->app->packages->find(...ShopCatalog::packageOf($productId)) !== null;
    }

    public function buy(array $params): void
    {
        $app = $this->app;

        // Defense in depth: the catalog itself already leaves out anything
        // installed (index() above), but this is a plain POST a crafted
        // request could still reach directly.
        if ($this->isInstalled($params['product'])) {
            Session::flash('error', $this->trans('core.admin.shop.error.already_installed'));
            $this->redirect('/admin/shop');
            return;
        }

        try {
            $result = $this->catalog()->startPurchase(
                $params['product'],
                (string) ($app->config['app']['url'] ?? ''),
                $app->url('/admin/shop', absolute: true) . '?purchase={reference}',
                $app->url('/admin/shop', absolute: true),
                mb_substr(trim(is_string($_POST['coupon'] ?? null) ? $_POST['coupon'] : ''), 0, 100)
            );
        } catch (RuntimeException $e) {
            Session::flash('error', $this->trans($e->getMessage()));
            // Back with the field for the code still open, to correct a slip.
            $this->redirect('/admin/shop' . ($e->getMessage() === 'core.admin.shop.error.invalid_coupon' ? '?coupon=' . rawurlencode($params['product']) : ''));
            return;
        }

        $app->settings->set(self::STARTED, (string) json_encode(array_slice([...$this->startedPurchases(), $result['reference']], -20)));

        header('Location: ' . $result['checkout_url']);
    }

    /** @return list<string> the references of the last purchases started on this site */
    private function startedPurchases(): array
    {
        $stored = json_decode($this->app->settings->get(self::STARTED), true);

        return is_array($stored) ? array_values(array_filter($stored, is_string(...))) : [];
    }

    private function catalog(): ShopCatalog
    {
        $app = $this->app;
        $licenseServerUrl = (string) ($app->config['update']['license_server'] ?? '');
        $http = $app->config['update']['license_http'] ?? new CurlHttpClient();

        return new ShopCatalog($http, $licenseServerUrl);
    }
}
