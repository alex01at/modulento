<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

/**
 * How dates are shown to people. Stored values stay "2027-01-06 09:00:00";
 * form fields, exports and comparisons keep using those. Only the notation
 * changes here, never the time zone.
 */
final class DateFormat
{
    public const SETTING = 'core.date_format';

    /** The choices in the administration; "auto" follows the language of the page. */
    public const FORMATS = ['auto', 'd.m.Y', 'd/m/Y', 'm/d/Y', 'j M Y', 'Y-m-d'];

    private const BY_LOCALE = ['de' => 'd.m.Y', 'en' => 'j M Y', 'ar' => 'd/m/Y'];

    /** The part of a stored value that is a day, without a time. */
    public static function date(?string $value, string $format, string $locale): string
    {
        $parts = self::parts($value);

        return $parts === null ? (string) $value : $parts[0]->format(self::pattern($format, $locale));
    }

    /** Day and time ("06.01.2027, 09:00"); only the day where the value has no time. */
    public static function dateTime(?string $value, string $format, string $locale): string
    {
        $parts = self::parts($value);
        if ($parts === null) {
            return (string) $value;
        }

        return $parts[0]->format(self::pattern($format, $locale)) . ($parts[1] === '' ? '' : ', ' . $parts[1]);
    }

    private static function pattern(string $format, string $locale): string
    {
        return $format !== 'auto' && in_array($format, self::FORMATS, true) ? $format : (self::BY_LOCALE[$locale] ?? 'Y-m-d');
    }

    /** @return array{0: \DateTimeImmutable, 1: string}|null null for anything that is not a stored date */
    private static function parts(?string $value): ?array
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2})(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $value, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return [new \DateTimeImmutable($m[1] . '-' . $m[2] . '-' . $m[3], new \DateTimeZone('UTC')), $m[4] ?? ''];
    }
}
