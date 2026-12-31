<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * The time zone of this site. Everything the software records itself
 * (Clock::now()) is UTC and is turned into this zone only when shown.
 * What somebody typed in - the start of an event, a birthday - already
 * is local time: it is shown as it is and compared with now(), never with
 * Clock::now().
 *
 * Belongs to one site and leaves PHP's own time zone alone, because one
 * process may serve several sites (Site\SiteCron).
 */
final class LocalTime
{
    public const SETTING = 'core.timezone';
    public const DEFAULT = 'Europe/Vienna';

    public function __construct(private Settings $settings)
    {
    }

    public function zone(): DateTimeZone
    {
        $name = $this->settings->get(self::SETTING, self::DEFAULT);

        return new DateTimeZone(self::isValid($name) ? $name : self::DEFAULT);
    }

    public static function isValid(string $name): bool
    {
        return in_array($name, DateTimeZone::listIdentifiers(), true);
    }

    /** @return array<string, string[]> region => names, for a grouped list */
    public static function choices(): array
    {
        $choices = [];
        foreach (DateTimeZone::listIdentifiers() as $name) {
            $choices[strstr($name, '/', true) ?: $name][] = $name;
        }

        return $choices;
    }

    /** Now as the clock on the wall shows it, written like a stored value. */
    public function now(int $offsetSeconds = 0): string
    {
        return $this->fromUtc(Clock::now($offsetSeconds));
    }

    /** Today's date here; $offsetDays counts calendar days, also when the clocks change. */
    public function today(int $offsetDays = 0): string
    {
        $today = substr($this->now(), 0, 10);

        return $offsetDays === 0 ? $today : (new DateTimeImmutable($today, new DateTimeZone('UTC')))->modify($offsetDays . ' days')->format('Y-m-d');
    }

    /**
     * A recorded time in this zone, written the same way. A day without a
     * time belongs to no zone and stays what it is, like anything else
     * that is not a recorded time.
     */
    public function fromUtc(?string $value): string
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value) !== 1) {
            return (string) $value;
        }

        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone($this->zone())->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return $value;
        }
    }
}
