<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\License\LicenseKeys;
use RuntimeException;

/**
 * Administration -> Extensions and themes: next to a product's own license
 * key, a subscription-backed license can ask the configured license server
 * (core.update.license_server, see Support\LicenseServerClient) for a link
 * to Stripe's own Billing Portal - where the customer cancels, reviews
 * invoices, or changes their payment method themselves. A plain one-time
 * license has no Stripe subscription behind it; the server is the one that
 * knows this and answers "no_subscription" rather than this class guessing.
 */
final class BillingPortal
{
    public function __construct(
        private HttpClient $http,
        private string $licenseServerUrl,
        private string $domain,
        private LicenseKeys $keys
    ) {
    }

    /** @throws RuntimeException a language key, on anything other than success */
    public function requestPortalLink(string $productId, string $returnUrl): string
    {
        if ($this->licenseServerUrl === '') {
            throw new RuntimeException('core.admin.licenses.error.no_server');
        }

        $key = $this->keys->find($productId);
        if ($key === null) {
            throw new RuntimeException('core.admin.licenses.error.no_license');
        }

        $response = $this->http->request(
            'POST',
            rtrim($this->licenseServerUrl, '/') . '/v1/billing-portal',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            json_encode(['license_key' => $key, 'domain' => $this->domain, 'return_url' => $returnUrl], JSON_UNESCAPED_SLASHES)
        );

        $body = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($body) || !is_string($body['portal_url'] ?? null)) {
            throw new RuntimeException(match (is_array($body) ? (string) ($body['error'] ?? '') : '') {
                'no_subscription' => 'core.admin.licenses.error.no_subscription',
                'domain_mismatch' => 'core.admin.licenses.error.domain_mismatch',
                'not_found' => 'core.admin.licenses.error.license_unknown',
                'rate_limited' => 'core.admin.licenses.error.rate_limited',
                default => 'core.admin.licenses.error.unreachable',
            });
        }

        return $body['portal_url'];
    }
}
