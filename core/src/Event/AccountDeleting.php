<?php

declare(strict_types=1);

namespace Modulento\Core\Event;

final class AccountDeleting
{
    /**
     * Dispatched before an account is deleted, while all its rows still
     * exist: the moment to delete files on disk that only those rows name.
     */
    public function __construct(public readonly int $accountId, public readonly string $email)
    {
    }
}
