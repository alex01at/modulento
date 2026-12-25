<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use InvalidArgumentException;
use ParagonIE_Sodium_Compat;
use Throwable;

/**
 * Checks that a release was signed by its author. The SHA-256 next to a
 * package comes from the same place as the package itself and only proves
 * that the download is complete; whoever controls that place (GitHub, the
 * license server) could replace both. The private key is in neither.
 *
 * A release carries "<zip>.sig": one Base64 Ed25519 signature per line, over
 * message(). One line made by one of the trusted keys is enough, so a new
 * key can be introduced while the old one is still in use.
 *
 * The statement names what the package is and its version, not only its
 * bytes: a genuine package cannot be passed off as another one, or an old
 * one as a new one. It names the package and not the repository, because the
 * same package is delivered from GitHub and from the license server.
 */
final class PackageSignature
{
    /** What message() calls the core itself. */
    public const CORE = 'core:modulento';

    /**
     * The keys official releases are signed with: the one in use, and a
     * spare one kept offline in case that one is lost or stolen. Whoever
     * builds a distribution of their own puts their own keys here.
     */
    private const OFFICIAL_KEYS = [
        'b5Eg2pB77eTzL+RpjDudnrjbfrITa+Q6IJyPK7gwXyQ=',
        'KJOZ31OKFbuPcMJalos591JsGPPtWDx+BnAb3XeVvlc=',
    ];

    /** The repositories whose packages are only taken with such a signature. */
    private const OFFICIAL_REPOSITORIES = 'alex01at/modulento*';

    /** @param string[] $publicKeys Base64 */
    public function __construct(private array $publicKeys)
    {
        foreach ($publicKeys as $key) {
            if (strlen((string) base64_decode($key, true)) !== 32) {
                throw new InvalidArgumentException('Not an Ed25519 public key');
            }
        }
    }

    public static function official(): self
    {
        return new self(self::OFFICIAL_KEYS);
    }

    /**
     * Whether a package from there has to be signed. Decided here, from the
     * name alone, and never by what the other side answers: leaving the
     * signature out must not be a way around it.
     */
    public static function isRequiredFor(string $repo): bool
    {
        return str_starts_with($repo, 'license:') || fnmatch(self::OFFICIAL_REPOSITORIES, $repo, FNM_CASEFOLD);
    }

    /** What is signed. $package is self::CORE, "extension:<id>" or "theme:<id>". */
    public static function message(string $package, string $version, string $sha256): string
    {
        return "modulento-release-v1\n{$package}\n{$version}\n" . strtolower($sha256) . "\n";
    }

    /**
     * @param ?string $signature content of the ".sig" file, null when there is none
     * @param string $sha256 of the file as it lies here, not what the release states
     * @throws UpdateException
     */
    public function verify(?string $signature, string $package, string $version, string $sha256): void
    {
        if ($signature === null || trim($signature) === '') {
            throw new UpdateException('core.update.error.signature_missing', ['version' => $version]);
        }

        $message = self::message($package, $version, $sha256);
        foreach (array_slice(preg_split('/\s+/', trim($signature)) ?: [], 0, 8) as $line) {
            $bytes = base64_decode($line, true);
            if ($bytes === false || strlen($bytes) !== 64) {
                continue;
            }
            foreach ($this->publicKeys as $key) {
                try {
                    // Uses the PHP extension where there is one and works,
                    // slower, without it: an update must not depend on it.
                    if (ParagonIE_Sodium_Compat::crypto_sign_verify_detached($bytes, $message, (string) base64_decode($key, true))) {
                        return;
                    }
                } catch (Throwable) {
                    // Not a point on the curve: just another wrong signature.
                }
            }
        }

        throw new UpdateException('core.update.error.signature', ['version' => $version]);
    }
}
