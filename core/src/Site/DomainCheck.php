<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

use Closure;

/**
 * Whether a domain already leads to this installation, asked before a site
 * is set up on it. The installation calls itself under that domain and
 * looks for a random word only it can know. public/index.php answers before
 * it looks for a site, as the domain does not belong to one yet.
 *
 * "No" is a hint, not proof: some hosts do not let a server call itself.
 */
final class DomainCheck
{
    public const PATH = '/modulento-domain-check';
    private const FILE = '/var/sites/domain-check.json';
    private const SECONDS = 60;

    /** @param (Closure(string): string)|null $fetch address => body, "" without an answer */
    public function __construct(private string $root, private ?Closure $fetch = null)
    {
        $this->root = rtrim($root, '/');
    }

    /** What to answer to a request for PATH; null outside a running check. */
    public static function answer(string $root): ?string
    {
        $file = rtrim($root, '/') . self::FILE;
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($data) && is_string($data['word'] ?? null) && (int) ($data['until'] ?? 0) >= time() ? $data['word'] : null;
    }

    /**
     * @param string[] $domains
     * @return array<string, string> domain => "https", "http" (arrives, but without a valid certificate) or "none"
     */
    public function run(array $domains): array
    {
        $file = $this->root . self::FILE;
        $word = bin2hex(random_bytes(16));
        $json = json_encode(['word' => $word, 'until' => time() + self::SECONDS]);
        $dir = dirname($file);
        if ((!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) || @file_put_contents($file, $json, LOCK_EX) !== strlen($json)) {
            throw new SiteException('core.site.error.not_writable', ['path' => 'var/sites']);
        }

        $fetch = $this->fetch ?? self::fetch(...);
        $found = [];
        try {
            foreach ($domains as $domain) {
                $found[$domain] = 'none';
                foreach (['https', 'http'] as $scheme) {
                    if (hash_equals($word, $fetch($scheme . '://' . $domain . self::PATH))) {
                        $found[$domain] = $scheme;
                        break;
                    }
                }
            }
        } finally {
            @unlink($file);
        }

        return $found;
    }

    private static function fetch(string $url): string
    {
        $ch = curl_init($url);
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR => 'http,https',
            CURLOPT_USERAGENT => 'Modulento',
            // The answer is one short word; anything longer is not ours.
            CURLOPT_WRITEFUNCTION => static function ($ch, string $part) use (&$body): int {
                $body .= $part;

                return strlen($body) > 64 ? 0 : strlen($part);
            },
        ]);
        curl_exec($ch);
        curl_close($ch);

        return $body;
    }
}
