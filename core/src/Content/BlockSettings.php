<?php

declare(strict_types=1);

namespace Modulento\Core\Content;

/**
 * The settings of one block (background, text style, shape, width, ...) as they
 * arrive from a form or the in-place editor, and what the width of the blocks
 * means for the rows of a page. Shared by the home page and the content pages.
 */
final class BlockSettings
{
    /** How much of a row, in sixths, each width takes. */
    public const UNITS = ['full' => 6, 'two_thirds' => 4, 'half' => 3, 'third' => 2];

    /**
     * Cleaned and validated; anything unknown is dropped.
     *
     * @param array<string, mixed> $input the "settings" part of one block's posted data
     * @return array<string, mixed>
     */
    public static function clean(string $type, array $input): array
    {
        $settings = [];
        if ($type === 'offers' || $type === 'providers' || $type === 'pages') {
            $settings['count'] = max(1, min(12, (int) ($input['count'] ?? 6)));
        }
        if ($type === 'image') {
            $settings['media'] = HomeLayout::cleanMedia((string) ($input['media'] ?? ''));
        }

        // The background applies to every block type, not just "image" above.
        $backgroundType = (string) ($input['background_type'] ?? '');
        if (in_array($backgroundType, ['color', 'gradient', 'image'], true)) {
            $settings['background_type'] = $backgroundType;
            if ($backgroundType !== 'image') {
                $colour = strtolower(trim((string) ($input['background_color'] ?? '')));
                if (HomeLayout::validColour($colour)) {
                    $settings['background_color'] = $colour;
                }
            }
            if ($backgroundType === 'gradient') {
                $colour2 = strtolower(trim((string) ($input['background_color2'] ?? '')));
                if (HomeLayout::validColour($colour2)) {
                    $settings['background_color2'] = $colour2;
                }
            }
            if ($backgroundType === 'image') {
                $settings['background_media'] = HomeLayout::cleanMedia((string) ($input['background_media'] ?? ''));
                if (is_numeric($input['background_opacity'] ?? null)) {
                    $settings['background_opacity'] = max(0, min(100, (int) $input['background_opacity']));
                }
            }
        }

        // Text colour is its own checkbox, not a "type" select like the
        // background above: a bare <input type="color"> always posts
        // some value (black, untouched), so without an explicit opt-in
        // every block would otherwise end up with a stored colour -
        // silently turning its text black the moment the form is saved.
        if (!empty($input['text_color_enabled'])) {
            $colour = strtolower(trim((string) ($input['text_color'] ?? '')));
            if (HomeLayout::validColour($colour)) {
                $settings['text_color'] = $colour;
            }
        }
        if (!empty($input['shadow'])) {
            $settings['shadow'] = true;
        }

        // The colour needs no checkbox of its own here: "top"/"bottom"
        // already gate whether it has any effect at all.
        // The forms ask for the edges in one choice; the two separate values are how it is
        // stored, and still accepted.
        $edges = $input['shape_edges'] ?? null;
        $shapeTop = is_string($edges) ? in_array($edges, ['top', 'both'], true) : !empty($input['shape_top']);
        $shapeBottom = is_string($edges) ? in_array($edges, ['bottom', 'both'], true) : !empty($input['shape_bottom']);
        if ($shapeTop || $shapeBottom) {
            $settings['shape_top'] = $shapeTop;
            $settings['shape_bottom'] = $shapeBottom;
            $shapeColour = strtolower(trim((string) ($input['shape_color'] ?? '')));
            if (HomeLayout::validColour($shapeColour)) {
                $settings['shape_color'] = $shapeColour;
            }
            $shapeStyle = (string) ($input['shape_style'] ?? '');
            if (isset(HomeLayout::SHAPES[$shapeStyle])) {
                $settings['shape_style'] = $shapeStyle;
            }
            $shapeSize = (string) ($input['shape_size'] ?? '');
            if (in_array($shapeSize, ['sm', 'md', 'lg'], true)) {
                $settings['shape_size'] = $shapeSize;
            }
            if (is_numeric($input['shape_opacity'] ?? null)) {
                $settings['shape_opacity'] = max(0, min(100, (int) $input['shape_opacity']));
            }
        }

        // 'full' is the default for a block with no 'width' at all - not
        // worth storing, one less thing for every existing block to carry.
        $width = (string) ($input['width'] ?? '');
        if ($width !== 'full' && in_array($width, HomeLayout::WIDTHS, true)) {
            $settings['width'] = $width;
        }

        return $settings;
    }

    /**
     * The width a new block gets when it is inserted after the given one without
     * saying which: the same as its neighbour while that still fits into the row,
     * else what is left of the row - so it stands beside it instead of below.
     *
     * @param list<array<string, mixed>> $blocks
     * @return array{width?: string}
     */
    public static function widthAfter(array $blocks, string $afterId): array
    {
        foreach (self::rows($blocks) as $row) {
            foreach ($row as $block) {
                if ($block['id'] !== $afterId) {
                    continue;
                }
                $width = self::width($block);
                if ($width === 'full') {
                    return [];
                }
                $rest = 6 - array_sum(array_map(fn (array $b) => self::UNITS[self::width($b)], $row));
                if (self::UNITS[$width] <= $rest || ($width === 'third' && $rest < 2)) {
                    return ['width' => $width];
                }
                $fitting = array_search($rest, self::UNITS, true);

                return $fitting === false ? [] : ['width' => $fitting];
            }
        }

        return [];
    }

    /**
     * The blocks as they stand side by side: a block that no longer fits starts
     * the next row, exactly like the browser wraps them.
     *
     * @param list<array<string, mixed>> $blocks
     * @return list<list<array<string, mixed>>>
     */
    public static function rows(array $blocks): array
    {
        $rows = [];
        $used = 7;
        foreach ($blocks as $block) {
            $units = self::UNITS[self::width($block)];
            if ($used + $units > 6) {
                $rows[] = [];
                $used = 0;
            }
            $rows[count($rows) - 1][] = $block;
            $used += $units;
        }

        return $rows;
    }

    /**
     * The blocks with these widths set, by id. Unknown ids and widths are ignored.
     *
     * @param list<array<string, mixed>> $blocks
     * @return list<array<string, mixed>>
     */
    public static function withWidths(array $blocks, mixed $widths): array
    {
        if (!is_array($widths)) {
            return $blocks;
        }
        foreach ($blocks as $i => $block) {
            $width = $widths[$block['id']] ?? null;
            if (!is_string($width) || !isset(self::UNITS[$width])) {
                continue;
            }
            unset($blocks[$i]['settings']['width']);
            if ($width !== 'full') {
                $blocks[$i]['settings']['width'] = $width;
            }
        }

        return $blocks;
    }

    private static function width(array $block): string
    {
        $width = $block['settings']['width'] ?? 'full';

        return is_string($width) && isset(self::UNITS[$width]) ? $width : 'full';
    }
}
