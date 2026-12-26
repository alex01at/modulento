<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

use RuntimeException;

/** A site that could not be read, created or changed; the message is a language key. */
final class SiteException extends RuntimeException
{
    /** @param array<string, string|int> $params */
    public function __construct(public readonly string $messageKey, public readonly array $params = [])
    {
        parent::__construct($messageKey . ($params !== [] ? ' ' . json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ''));
    }
}
