<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\License\LicenseKeys;

/**
 * Releases of a product an operator sells under its own license, gated by a
 * license server the operator runs (not this installation, and not GitHub).
 * The license key never travels with the package's own zip - the server
 * decides whether this domain, with this key, gets a release at all, and
 * only then hands back a short-lived download address of its own.
 *
 * $repo is "license:<product>" (see Package\Packages::isLicensedRepo()); the
 * part after the colon is sent as the product id. There is one client per
 * installation, configured with the server's own base address; which key to
 * send for which product comes from License\LicenseKeys, looked up by
 * product id at the moment of the call - a key an operator never entered
 * simply answers as "no license for this product".
 */
final class LicenseServerClient implements ReleaseSource
{
    public function __construct(
        private HttpClient $http,
        private string $serverUrl,
        private string $domain,
        private LicenseKeys $keys
    ) {
    }

    public function latest(string $repo): array
    {
        $product = self::productOf($repo);
        // The product's own key, or the master license, which covers every product.
        $key = $this->keys->find($product) ?: $this->keys->findMaster();
        if ($key === null || $key === '') {
            throw new UpdateException('core.update.error.license_missing', ['product' => $product]);
        }

        $response = $this->http->request(
            'POST',
            rtrim($this->serverUrl, '/') . '/v1/releases/latest',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            json_encode(['license_key' => $key, 'product' => $product, 'domain' => $this->domain], JSON_UNESCAPED_SLASHES)
        );

        $body = json_decode($response['body'], true);

        if ($response['status'] !== 200) {
            $error = is_array($body) ? (string) ($body['error'] ?? '') : '';
            $errorKey = self::errorKey($error);

            throw new UpdateException($errorKey, $errorKey === 'core.update.error.unreachable' ? ['status' => $response['status']] : ['product' => $product]);
        }

        $result = self::parseRelease($body);
        if ($result === null) {
            throw new UpdateException('core.update.error.invalid_response');
        }

        return $result;
    }

    /**
     * What the license server makes of a key entered as a master license.
     * Asked for a product that cannot exist: the server refuses a key sold
     * for one product (without binding it to this domain), while a master
     * license passes that check and only then fails for want of a release.
     *
     * @return string "ok", "not_master" (a key for one product, or an unknown
     *         one), "expired", "revoked", "domain_mismatch", "rate_limited",
     *         or "unreachable" for anything that settles nothing
     */
    public function checkMaster(#[\SensitiveParameter] string $key): string
    {
        $response = $this->http->request(
            'POST',
            rtrim($this->serverUrl, '/') . '/v1/releases/latest',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            (string) json_encode(['license_key' => $key, 'product' => LicenseKeys::MASTER_ID, 'domain' => $this->domain], JSON_UNESCAPED_SLASHES)
        );
        $body = json_decode($response['body'], true);
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        // Status and wording together: a gateway's own 502 or 404 page says nothing about the key.
        return match ([$response['status'], $error]) {
            [502, 'unreachable'] => 'ok',
            [404, 'not_found'] => 'not_master',
            [403, 'expired'] => 'expired',
            [403, 'revoked'] => 'revoked',
            [403, 'domain_mismatch'] => 'domain_mismatch',
            [429, 'rate_limited'] => 'rate_limited',
            default => 'unreachable',
        };
    }

    /**
     * The same lookup as latest(), but for a repository the license server
     * caches without any license key at all (the operator's own free, open
     * extensions and themes - see the server's "public_cache" product
     * flag) - a speedup/fallback only, never required: anything other than
     * a well-formed release answers null, so the caller (ReleaseSourceResolver)
     * just asks GitHub directly instead, exactly as if this method did not
     * exist.
     *
     * @return array{version: string, published_at: string, changelog: string, assets: array<string, string>}|null
     */
    public function latestPublic(string $repo): ?array
    {
        $response = $this->http->request(
            'POST',
            rtrim($this->serverUrl, '/') . '/v1/releases/public',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            json_encode(['repo' => $repo, 'domain' => $this->domain], JSON_UNESCAPED_SLASHES)
        );

        if ($response['status'] !== 200) {
            return null;
        }

        return self::parseRelease(json_decode($response['body'], true));
    }

    /** @return array{version: string, published_at: string, changelog: string, assets: array<string, string>}|null */
    private static function parseRelease(mixed $body): ?array
    {
        $version = is_array($body) && is_string($body['version'] ?? null) ? $body['version'] : '';
        if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
            return null;
        }

        $assets = [];
        foreach ($body['assets'] ?? [] as $name => $url) {
            if (is_string($name) && is_string($url)) {
                $assets[$name] = $url;
            }
        }

        return [
            'version' => $version,
            'published_at' => (string) ($body['published_at'] ?? ''),
            'changelog' => (string) ($body['changelog'] ?? ''),
            'assets' => $assets,
        ];
    }

    public function checksum(string $url): string
    {
        $response = $this->http->request('GET', $url, ['Accept' => 'text/plain']);

        if ($response['status'] !== 200 || preg_match('/^([0-9a-f]{64})\b/i', trim($response['body']), $matches) !== 1) {
            throw new UpdateException('core.update.error.download', ['reason' => 'sha256, HTTP ' . $response['status']]);
        }

        return strtolower($matches[1]);
    }

    public function signature(string $url): string
    {
        $response = $this->http->request('GET', $url, ['Accept' => 'text/plain']);
        if ($response['status'] !== 200) {
            throw new UpdateException('core.update.error.download', ['reason' => 'sig, HTTP ' . $response['status']]);
        }

        return $response['body'];
    }

    public function download(string $url, string $targetPath): void
    {
        $response = $this->http->request('GET', $url, ['Accept' => 'application/octet-stream']);

        if ($response['status'] !== 200 || file_put_contents($targetPath, $response['body']) === false) {
            @unlink($targetPath);
            throw new UpdateException('core.update.error.download', ['reason' => 'HTTP ' . $response['status']]);
        }
    }

    /** The product id a "license:<product>" repo string names. */
    public static function productOf(string $repo): string
    {
        return substr($repo, strlen('license:'));
    }

    private static function errorKey(string $error): string
    {
        return match ($error) {
            'expired' => 'core.update.error.license_expired',
            'domain_mismatch' => 'core.update.error.license_domain',
            'revoked' => 'core.update.error.license_revoked',
            'not_found' => 'core.update.error.license_unknown',
            default => 'core.update.error.unreachable',
        };
    }
}
