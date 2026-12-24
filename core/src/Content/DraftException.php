<?php

declare(strict_types=1);

namespace Modulento\Core\Content;

use RuntimeException;

/** A draft that could not be changed or published; the message is a language key. */
final class DraftException extends RuntimeException
{
    /** Somebody else (or another tab) changed the draft meanwhile. */
    public const OUTDATED = 'core.draft.error.outdated';
    /** The published page itself changed since the draft was started. */
    public const LIVE_CHANGED = 'core.draft.error.live_changed';
    /** The tables arrive with a migration that has not run yet. */
    public const UNAVAILABLE = 'core.draft.error.unavailable';
}
