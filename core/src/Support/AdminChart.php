<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\App;

/**
 * The small column charts of the admin dashboard, one column (or one per
 * series, side by side) for each month. Turns plain numbers into what
 * dashboard/chart.twig draws: percentages for SVG attributes, because the
 * CSP forbids inline styles, and the formatted texts beside them.
 */
final class AdminChart
{
    /** @return list<string> the last $count months up to the current one, "YYYY-MM", oldest first */
    public static function months(int $count = 12): array
    {
        [$year, $month] = array_map('intval', explode('-', substr(Clock::now(), 0, 7)));
        $months = [];
        for ($back = $count - 1; $back >= 0; $back--) {
            $index = $year * 12 + $month - 1 - $back;
            $months[] = sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
        }

        return $months;
    }

    /**
     * How many rows fall into each of the months.
     *
     * @param list<string> $months
     * @param iterable<string> $dates anything that starts with "YYYY-MM"
     * @return list<int>
     */
    public static function countPerMonth(array $months, iterable $dates): array
    {
        $counts = array_fill_keys($months, 0);
        foreach ($dates as $date) {
            $month = substr((string) $date, 0, 7);
            if (isset($counts[$month])) {
                $counts[$month]++;
            }
        }

        return array_values($counts);
    }

    /**
     * @param array{months: list<string>, series: list<array{label_key: string, values: list<int>}>, path?: string, link_key?: string, money?: bool} $data
     *        "money" says the values are cents. Nothing but zeros shows nothing.
     * @return array<string, mixed> for the template, or [] to leave the tile out
     */
    public static function prepare(App $app, string $labelKey, array $data): array
    {
        $months = $data['months'] ?? [];
        $series = $data['series'] ?? [];
        $peak = max(0, ...array_merge([0], ...array_map(fn (array $one): array => array_values($one['values']), $series)));
        if ($months === [] || $peak === 0) {
            return [];
        }

        $money = $data['money'] ?? false;
        $locale = $app->translator->locale();
        $text = fn (int $value): string => $money
            ? Money::format($value, $app->offers->currency(), $locale)
            : number_format($value, 0, '', $locale === 'de' ? '.' : ',');
        $top = self::scale($peak, $money ? 100 : 1);

        $columns = [];
        foreach ($months as $i => $month) {
            $bars = [];
            foreach ($series as $one) {
                $value = max(0, (int) ($one['values'][$i] ?? 0));
                $bars[] = ['height' => round($value / $top * 100, 2), 'text' => $text($value)];
            }
            $name = $app->translator->trans('core.admin.chart.month.' . (int) substr($month, 5, 2));
            $columns[] = ['label' => $name, 'title' => $name . ' ' . substr($month, 0, 4), 'bars' => $bars];
        }

        return [
            'title_key' => $labelKey,
            'path' => $data['path'] ?? null,
            'link_key' => $data['link_key'] ?? null,
            'series' => array_column($series, 'label_key'),
            'columns' => $columns,
            'top' => $money ? preg_replace('/[.,]00(?=\D|$)/', '', $text($top)) : $text($top),
        ];
    }

    /** The end of the axis: the next 1, 2, 2.5 or 5 times a power of ten, in whole units. */
    private static function scale(int $peak, int $unit): int
    {
        $units = max(1, (int) ceil($peak / $unit));
        for ($power = 1; ; $power *= 10) {
            foreach ([1, 2, 2.5, 5] as $step) {
                $end = $step * $power;
                if ($end >= $units && floor($end) === (float) $end) {
                    return (int) $end * $unit;
                }
            }
        }
    }
}
