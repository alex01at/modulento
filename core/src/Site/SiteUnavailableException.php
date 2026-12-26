<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

use RuntimeException;

/** The site exists but must not answer now: locked, not set up, or its database is behind the code. */
final class SiteUnavailableException extends RuntimeException
{
}
