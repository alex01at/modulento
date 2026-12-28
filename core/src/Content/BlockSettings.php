<?php

declare(strict_types=1);

namespace Modulento\Core\Content;

use Modulento\Core\Support\Design;

/**
 * The settings of one block (background, text style, shape, width, ...) as they
 * arrive from a form or the in-place editor, and what the width of the blocks
 * means for the rows of a page. Shared by the home page and the content pages.
 */
final class BlockSettings
{
    /** How much of a row, in sixths, each width takes. */
    public const UNITS = ['full' => 6, 'two_thirds' => 4, 'half' => 3, 'third' => 2];

    /** The distances to choose from, inside and around a block; the large ones shrink with the screen. */
    public const SPACES = [
        'none' => '0',
        'sm' => '1rem',
        'md' => 'clamp(1.25rem, 4vw, 2.5rem)',
        'lg' => 'clamp(1.75rem, 7vw, 5rem)',
        'xl' => 'clamp(2.25rem, 11vw, 8rem)',
    ];
    public const SPACE_FIELDS = ['pad_top', 'pad_bottom', 'pad_left', 'pad_right', 'gap_top', 'gap_bottom', 'gap_left', 'gap_right'];
    public const CORNERS = ['all', 'top', 'bottom'];
    public const EFFECTS = ['fade', 'rise'];
    /** The screens a block can be left out on, by the width they have. */
    public const DEVICES = [
        'phone' => '(max-width: 40rem)',
        'tablet' => '(min-width: 40.01rem) and (max-width: 64rem)',
        'desktop' => '(min-width: 64.01rem)',
    ];
    /** Settings that are a number: smallest, largest, and what applies when it is not set. */
    public const NUMBERS = [
        'radius' => [0, 80, 0],
        'shadow_x' => [-20, 20, 2],
        'shadow_y' => [-20, 20, 2],
        'shadow_blur' => [0, 40, 6],
        'shadow_opacity' => [0, 100, 60],
        'overlay_opacity' => [0, 100, 0],
    ];

    /**
     * What the templates and forms read: every setting, with the value that
     * applies when it is not stored. Everything clean() can keep has to be here -
     * a form shows these values, and saving it would lose whatever is missing.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function view(array $settings): array
    {
        $text = fn (string $name, string $default = ''): string => is_scalar($settings[$name] ?? null) ? (string) $settings[$name] : $default;
        $percent = fn (string $name): int => max(0, min(100, (int) ($settings[$name] ?? 100)));
        $view = [
            'count' => max(1, min(12, (int) ($settings['count'] ?? 6))),
            'media' => $text('media'),
            // The raw values, for the forms to show what is set - the computed CSS itself is
            // never inline (the site's CSP has no style-src 'unsafe-inline'), it comes from
            // HomeLayout::cssFor(), served as part of the design stylesheet.
            'background_type' => $text('background_type'),
            'background_color' => $text('background_color'),
            'background_color2' => $text('background_color2'),
            'background_media' => $text('background_media'),
            'background_opacity' => $percent('background_opacity'),
            'background_position' => implode(' ', self::position($settings['background_position'] ?? null) ?? [50, 50]),
            'background_fixed' => !empty($settings['background_fixed']),
            'overlay_color' => $text('overlay_color'),
            'text_color' => $text('text_color'),
            'font' => isset(Design::FONTS[$text('font')]) ? $text('font') : '',
            'shadow' => self::shadow($settings),
            'shadow_color' => $text('shadow_color'),
            'shape_top' => (bool) ($settings['shape_top'] ?? false),
            'shape_bottom' => (bool) ($settings['shape_bottom'] ?? false),
            'shape_color' => $text('shape_color'),
            'shape_style' => $text('shape_style', 'wave'),
            'shape_opacity' => $percent('shape_opacity'),
            'shape_size' => $text('shape_size', 'md'),
            'radius_corners' => self::corners($settings),
            // 'full' (the default) stands alone; the others let this block
            // sit side by side with the next ones - rendered by wrapping
            // each block in a '.block-col-<width>' element, see home.twig.
            'width' => $text('width', 'full'),
            'anchor' => self::cleanAnchor($settings['anchor'] ?? ''),
            'effect' => in_array($settings['effect'] ?? null, self::EFFECTS, true) ? $settings['effect'] : '',
        ];
        foreach (self::SPACE_FIELDS as $name) {
            $view[$name] = self::space($settings, $name) ?? '';
        }
        foreach (array_keys(self::NUMBERS) as $name) {
            $view[$name] = self::number($settings, $name);
        }
        foreach (array_keys(self::DEVICES) as $device) {
            $view['hide_' . $device] = !empty($settings['hide_' . $device]);
        }

        return $view;
    }

    /**
     * A block of a page's view that has an anchor or an effect is drawn through
     * a template of the core around its own: it puts a marker before the block,
     * so no theme has to know about either.
     *
     * @param array<string, mixed> $view
     * @return array<string, mixed>
     */
    public static function framed(array $view): array
    {
        return $view['anchor'] === '' && $view['effect'] === ''
            ? $view : ['template' => 'home/_framed.twig', 'inner_template' => $view['template']] + $view;
    }

    /** A number setting within its limits. */
    public static function number(array $settings, string $name): int
    {
        [$min, $max, $default] = self::NUMBERS[$name];

        return is_numeric($settings[$name] ?? null) ? max($min, min($max, (int) $settings[$name])) : $default;
    }

    /** "outline", "drop" or "" - a plain true is the outline, the one shadow there was at first. */
    public static function shadow(array $settings): string
    {
        $shadow = $settings['shadow'] ?? '';

        return match (true) {
            $shadow === 'drop' => 'drop',
            in_array($shadow, [true, 1, '1', 'outline'], true) => 'outline',
            default => '',
        };
    }

    public static function corners(array $settings): string
    {
        return in_array($settings['radius_corners'] ?? null, self::CORNERS, true) ? $settings['radius_corners'] : 'all';
    }

    /** The name of a distance, or null when the theme decides. */
    public static function space(array $settings, string $name): ?string
    {
        // Both sides had one value at first, "pad_side"; saving the block stores the two.
        $space = ($settings[$name] ?? '') ?: ($name === 'pad_left' || $name === 'pad_right' ? $settings['pad_side'] ?? null : null);

        return is_string($space) && isset(self::SPACES[$space]) ? $space : null;
    }

    /** @return ?array{0: int, 1: int} the point of a picture that stays in view, in percent: across, down */
    public static function position(mixed $value): ?array
    {
        return is_string($value) && preg_match('/^\s*(\d{1,3})\s*%?[\s,;]+(\d{1,3})\s*%?\s*$/', $value, $match) === 1
            ? [min(100, (int) $match[1]), min(100, (int) $match[2])] : null;
    }

    /** The part of an address after "#": small letters, digits and dashes. */
    public static function cleanAnchor(mixed $value): string
    {
        return is_string($value) ? trim(substr(Pages::slugify(ltrim(trim($value), '#')), 0, 40), '-') : '';
    }

    /**
     * The blocks with every anchor used once: the first block keeps it, unless
     * another one had it before the block $changed was given it.
     *
     * @param list<array<string, mixed>> $blocks
     * @return list<array<string, mixed>>
     */
    public static function uniqueAnchors(array $blocks, ?string $changed = null): array
    {
        $order = array_keys($blocks);
        usort($order, fn (int $a, int $b): int => [($blocks[$a]['id'] ?? '') === $changed, $a] <=> [($blocks[$b]['id'] ?? '') === $changed, $b]);
        $taken = [];
        foreach ($order as $i) {
            $anchor = $wanted = self::cleanAnchor($blocks[$i]['settings']['anchor'] ?? '');
            if ($wanted === '') {
                continue;
            }
            for ($n = 2; isset($taken[$anchor]); $n++) {
                $anchor = $wanted . '-' . $n;
            }
            $taken[$anchor] = true;
            $blocks[$i]['settings']['anchor'] = $anchor;
        }

        return $blocks;
    }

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
                $position = self::position($input['background_position'] ?? null);
                if ($position !== null && $position !== [50, 50]) {
                    $settings['background_position'] = implode(' ', $position);
                }
                if (!empty($input['background_fixed'])) {
                    $settings['background_fixed'] = true;
                }
                if (self::number($input, 'overlay_opacity') > 0) {
                    $settings['overlay_opacity'] = self::number($input, 'overlay_opacity');
                    $overlay = strtolower(trim((string) ($input['overlay_color'] ?? '')));
                    if (HomeLayout::validColour($overlay)) {
                        $settings['overlay_color'] = $overlay;
                    }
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
        if (is_string($input['font'] ?? null) && isset(Design::FONTS[$input['font']])) {
            $settings['font'] = $input['font'];
        }
        $shadow = self::shadow($input);
        if ($shadow !== '') {
            $settings['shadow'] = $shadow;
        }
        if ($shadow === 'drop') {
            foreach (['shadow_x', 'shadow_y', 'shadow_blur', 'shadow_opacity'] as $name) {
                $settings[$name] = self::number($input, $name);
            }
            $shadowColour = strtolower(trim((string) ($input['shadow_color'] ?? '')));
            if (HomeLayout::validColour($shadowColour)) {
                $settings['shadow_color'] = $shadowColour;
            }
        }

        // Distances left empty are the theme's; "none" really is none.
        foreach (self::SPACE_FIELDS as $name) {
            $space = self::space($input, $name);
            if ($space !== null) {
                $settings[$name] = $space;
            }
        }
        if (self::number($input, 'radius') > 0) {
            $settings['radius'] = self::number($input, 'radius');
            if (self::corners($input) !== 'all') {
                $settings['radius_corners'] = self::corners($input);
            }
        }

        foreach (array_keys(self::DEVICES) as $device) {
            if (!empty($input['hide_' . $device])) {
                $settings['hide_' . $device] = true;
            }
        }
        $anchor = self::cleanAnchor($input['anchor'] ?? '');
        if ($anchor !== '') {
            $settings['anchor'] = $anchor;
        }
        if (in_array($input['effect'] ?? null, self::EFFECTS, true)) {
            $settings['effect'] = $input['effect'];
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
