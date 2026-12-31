<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

/**
 * The design values an administrator can change without touching a theme:
 * the accent and background colours, the text colour, the font and the
 * corner radius. They are written as one small stylesheet that a theme's
 * page loads after its own; the theme's templates stay as they are.
 *
 * Colours apply to the light colour scheme. Where the device or the account
 * asks for dark, the theme's dark colours stay in charge.
 */
final class Design
{
    public const SETTING = 'core.design';
    public const FONTS = [
        'system' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
        'serif' => 'Georgia, "Times New Roman", serif',
        'humanist' => '"Gill Sans", "Gill Sans MT", "Trebuchet MS", sans-serif',
        'mono' => 'ui-monospace, "SFMono-Regular", Menlo, Consolas, monospace',
    ];
    public const DEFAULTS = [
        'accent' => '#1f5fbf',
        'ground' => '#ffffff',
        'text' => '#1c2430',
        'font' => 'system',
        'radius' => 5,
        'page_width' => 'theme',
        'page_width_size' => 1200,
        'page_width_unit' => 'px',
    ];
    private const MAX_RADIUS = 24;
    /** "theme" is the width the theme comes with; the size only counts for "boxed". */
    public const PAGE_WIDTHS = ['theme', 'boxed', 'full'];
    /** Smallest and largest size of a boxed page, by unit. */
    public const PAGE_WIDTH_LIMITS = ['px' => [480, 3840], '%' => [40, 100]];

    /** The bar of a sign-in as another account: on every theme. */
    private const SIGN_IN_AS_CSS = <<<'CSS'
.impersonation { position: sticky; top: 0; z-index: 40; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem 1rem; padding: .5rem 1rem; background: #f0a500; color: #1c1600; font-weight: 600; }
.impersonation .inline-form { margin: 0; }
CSS;

    /**
     * A block's optional width (Content\HomeLayout::WIDTHS, '.block-col-<width>'
     * on the wrapper every theme's home.twig/page.twig puts around each
     * block, see those templates): lets consecutive non-full blocks sit
     * side by side instead of always stacking - one shared rule for every
     * theme, same reasoning as controls() below: themeable per block via
     * its own background/shape settings, but the columns themselves are
     * not a thing a theme should have to reimplement.
     */
    private const LAYOUT_CSS = <<<'CSS'
.block-stack { display: flex; flex-wrap: wrap; column-gap: 1.5rem; row-gap: 0; }
.block-col { min-width: 0; }
.block-col-full { flex: 0 0 100%; }
.block-col-half { flex: 0 0 calc(50% - .75rem); }
.block-col-third { flex: 0 0 calc(33.333% - 1rem); }
.block-col-two_thirds { flex: 0 0 calc(66.666% - .5rem); }
@media (max-width: 40rem) {
    .block-stack > .block-col { flex-basis: 100%; }
}
/* No picture is wider than its block (on a phone, say); a theme's own rules win. */
:where(.block-stack) img { max-width: 100%; height: auto; }
/* A page of an extension: its coloured blocks are as wide as the window (HomeLayout::boxCss()),
   which counts the scrollbar in. */
main:has(.block-page) { overflow-x: clip; }
/* Where a link to a block leads (its "Anker"): below a header that stays at the top -
   a guess, until block-marks.js has measured it. */
.block-mark { display: block; scroll-margin-top: 6rem; }
@media (prefers-reduced-motion: no-preference) {
    html:has(.block-mark[id]):not(:has(.inline-bar)) { scroll-behavior: smooth; }
}
CSS;

    /** The look of the in-place editing tools and of the text editor, for every theme. */
    private const EDITING_CSS = <<<'CSS'
/* Editing a page in place (administrators, ?edit=1). The tools work without scripts. */
.inline-bar { margin: 0 0 1.25rem; padding: .75rem 1rem; border: 2px dashed var(--accent); border-radius: .6rem; background: var(--surface); display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; justify-content: space-between; }
.inline-bar p { margin: 0; }
.inline-add { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; margin: 0; }
.inline-add select { width: auto; }
.inline-tools { margin: 1rem 0 .5rem; padding: .75rem 1rem; border: 1px dashed var(--accent); border-radius: .5rem; background: var(--surface); font-size: .9rem; }
.inline-tools.is-hidden-block { opacity: .6; }
.inline-tools p { margin: 0 0 .4rem; }
.inline-name .badge { margin-left: .4rem; }
.inline-steps { display: flex; flex-wrap: wrap; gap: .4rem; margin: 0 0 .5rem; }
.inline-steps button { min-width: 2.4rem; }
.inline-edit summary, .inline-settings summary { cursor: pointer; color: var(--accent); font-weight: 600; }
.inline-edit-form, .inline-settings-form { display: grid; gap: .6rem; margin-top: .6rem; }
.inline-edit-form .field, .inline-settings-form .field { display: grid; gap: .25rem; }
.inline-edit-form input, .inline-edit-form textarea, .inline-edit-form select,
.inline-settings-form input:not([type="checkbox"], [type="radio"], [type="color"]), .inline-settings-form select { width: 100%; }

/* "Text bearbeiten" as a dialog, built by inline-edit.js - without it, the details element
   above still unfolds in place, so the page works without scripts either way. */
.inline-edit-dialog { width: min(34rem, 100% - 2rem); max-height: min(80vh, 100% - 2rem); padding: 1.25rem; border: 0; border-radius: var(--radius); background: var(--ground); color: var(--text); box-shadow: var(--shadow); }
.inline-edit-dialog::backdrop { background: rgb(0 0 0 / .5); }
.inline-edit-dialog-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: .9rem; }
.inline-edit-dialog-head p { margin: 0; font-weight: 600; }
.inline-edit-dialog-close { width: 2rem; height: 2rem; padding: 0; border: 0; background: none; color: var(--text); font-size: 1.3rem; line-height: 1; cursor: pointer; }
.inline-edit-dialog-close:hover, .inline-edit-dialog-close:focus-visible { color: var(--accent); }
.inline-edit-dialog .inline-edit-form { max-height: calc(80vh - 5rem); overflow-y: auto; }

/* "Einstellungen": its form moves into the one shared left-side panel (_settings_panel.twig),
   built by inline-edit.js - without it, the details element above still unfolds in place.
   z-index well above anything a theme's own header/nav uses (seen up to 100) - the panel is
   meant to stay on top of the whole page while editing, not get hidden behind a sticky header. */
.inline-settings-panel { position: fixed; inset-inline-start: 0; top: 0; bottom: 0; width: var(--inline-settings-width); overflow-y: auto; background: var(--ground); color: var(--text); border-inline-end: 1px solid var(--line); box-shadow: var(--shadow); z-index: 200; padding: 1rem; }
.inline-settings-panel-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: .9rem; }
.inline-settings-panel-head p { margin: 0; font-weight: 600; }
.inline-settings-panel-close { width: 2rem; height: 2rem; padding: 0; border: 0; background: none; color: var(--text); font-size: 1.3rem; line-height: 1; cursor: pointer; }
.inline-settings-panel-close:hover, .inline-settings-panel-close:focus-visible { color: var(--accent); }
.inline-block.is-settings-active { outline: 2px solid var(--accent); outline-offset: .25rem; border-radius: var(--radius); }
/* The page content is pushed aside, not covered, while the panel is open. */
:root { --inline-settings-width: min(22rem, 90vw); }
body.inline-settings-open { margin-inline-start: var(--inline-settings-width); transition: margin-inline-start .15s ease; }

/* The text editor of the in-place editing (editor.js). */
.editor { border: 1px solid var(--line); border-radius: 6px; background: var(--card); }
.editor-bar { display: flex; flex-wrap: wrap; gap: .25rem; padding: .4rem; border-bottom: 1px solid var(--line); background: var(--bg); border-radius: 6px 6px 0 0; }
.editor-button { padding: .25rem .55rem; border: 1px solid var(--line); border-radius: 4px; background: var(--card); color: var(--text); font-size: .8rem; cursor: pointer; }
.editor-button:hover, .editor-button[aria-pressed="true"] { border-color: var(--primary); color: var(--link); }
.editor-bold { font-weight: 700; }
.editor-italic { font-style: italic; }
.editor-area { min-height: 16rem; max-height: 40rem; overflow-y: auto; padding: .75rem 1rem; color: var(--text); line-height: 1.6; }
.editor-area:focus { outline: 2px solid var(--primary); outline-offset: -2px; }
.editor-area blockquote { margin: .5rem 0; padding-left: 1rem; border-left: 3px solid var(--line); color: var(--muted); }
.editor textarea { display: none; }
.editor.editor-source .editor-area { display: none; }
.editor.editor-source textarea { display: block; width: 100%; min-height: 16rem; border: 0; border-radius: 0 0 6px 6px; font-family: ui-monospace, monospace; font-size: .85rem; }
/* Texts on the spot, the "+" between blocks, the status line. */
.inline-editable { border-radius: .2rem; cursor: text; }
.inline-editable:hover, .inline-editable:focus-visible { outline: 1px dashed var(--accent); outline-offset: .3rem; }
/* White with a dark halo, not the accent colour: a home block may have a
   background of its own (see HomeLayout's background feature) in any
   colour, including one the accent itself would disappear against. */
.inline-editable:hover::after { content: " ✎"; color: #fff; text-shadow: 0 0 2px #000, 0 0 4px #000; font-size: .6em; vertical-align: middle; }
/* A text still empty: something to see and to click. */
.inline-editable:empty { min-height: 1.4em; }
.inline-editable:empty:not(.is-editing)::before { content: "✎ …"; opacity: .5; }
.inline-editable[data-hint]:empty:not(.is-editing)::before { content: "✎ " attr(data-hint); }
.inline-editable:empty:hover::after { content: none; }
.inline-editable.is-editing { outline: 2px solid var(--accent); background: var(--surface); }
.inline-block { position: relative; }
.inline-off { margin: .5rem 0; color: var(--muted); font-size: .9rem; }
.inline-plus { margin: .75rem 0; text-align: center; }
.inline-plus summary { list-style: none; display: inline-flex; align-items: center; justify-content: center; width: 2.2rem; height: 2.2rem; border-radius: 50%; border: 2px dashed var(--accent); color: var(--accent); font-size: 1.3rem; font-weight: 700; cursor: pointer; }
.inline-plus summary::-webkit-details-marker { display: none; }
.inline-plus[open] summary { background: var(--accent); color: #fff; border-style: solid; }
.inline-plus-form { display: flex; flex-wrap: wrap; gap: .4rem; justify-content: center; margin-top: .5rem; }
.inline-plus-form button { padding: .35rem .8rem; border: 1px solid var(--accent); border-radius: 999px; background: var(--ground); color: var(--accent); font: inherit; cursor: pointer; }
.inline-plus-form button:hover { background: var(--accent); color: #fff; }
.inline-status { position: fixed; left: 50%; bottom: 1rem; transform: translateX(-50%); margin: 0; padding: .5rem 1rem; border-radius: .5rem; background: var(--ground); box-shadow: var(--shadow); z-index: 50; }
.inline-status.is-error { color: var(--error); }
.inline-status:empty { display: none; }
/* The toolbar of a rich text, and the line with the name and the steps of a block. */
.inline-wysiwyg { display: flex; flex-wrap: wrap; gap: .3rem; margin: 0 0 .4rem; padding: .3rem; border: 1px solid var(--accent); border-radius: .4rem; background: var(--ground); }
.inline-wysiwyg button { min-width: 2rem; padding: .25rem .5rem; border: 1px solid var(--line); border-radius: .3rem; background: var(--surface); color: var(--text); font: inherit; font-size: .85rem; cursor: pointer; }
.inline-wysiwyg button:hover { border-color: var(--accent); color: var(--accent); }
.inline-wysiwyg .inline-wysiwyg-bold { font-weight: 700; }
.inline-wysiwyg .inline-wysiwyg-italic { font-style: italic; }
.inline-wysiwyg-color { width: 2rem; height: 1.9rem; padding: 2px; border: 1px solid var(--line); border-radius: .3rem; background: var(--surface); cursor: pointer; }
.inline-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .4rem .75rem; }
.inline-head p { margin: 0; }
.inline-grip { cursor: grab; color: var(--muted, #888); font-size: 1.1em; user-select: none; touch-action: none; }
.inline-block.is-dragging { opacity: .4; }
body.inline-dragging { cursor: grabbing; user-select: none; }
body.inline-dragging .inline-grip { cursor: grabbing; }
.inline-marker { position: fixed; z-index: 210; border-radius: 3px; background: var(--accent); box-shadow: 0 0 0 2px var(--ground); pointer-events: none; }
.inline-marker[hidden] { display: none; }
/* The free rest of a row, and the "+" at the left and right edge of a block. */
.inline-slot { display: flex; align-items: center; justify-content: center; min-height: 8rem; margin: 1rem 0; border: 2px dashed var(--accent); border-radius: .5rem; }
.inline-slot .inline-plus { padding: .5rem; }
.inline-side { position: absolute; top: 50%; z-index: 6; margin: 0; transform: translateY(-50%); }
.inline-side-before { inset-inline-start: .15rem; text-align: start; }
.inline-side-after { inset-inline-end: .15rem; text-align: end; }
.inline-side summary { width: 1.9rem; height: 1.9rem; font-size: 1.1rem; background: var(--ground); }
.inline-side[open] { z-index: 30; }
.inline-side .inline-plus-form { width: 15rem; max-width: 70vw; padding: .6rem; border: 1px solid var(--line); border-radius: .5rem; background: var(--ground); box-shadow: var(--shadow); }
.inline-steps { display: flex; flex-wrap: wrap; gap: .3rem; margin: 0; }
.inline-steps button { padding: .2rem .55rem; font-size: .8rem; }
.inline-tools { padding: .5rem .75rem; }
.inline-tools .inline-edit { margin-top: .4rem; }
.inline-widget { margin-top: .4rem; }
.inline-widget summary { cursor: pointer; color: var(--accent); font-weight: 600; font-size: .9rem; }
.inline-widget-form { display: flex; flex-wrap: wrap; gap: .4rem; align-items: center; margin-top: .4rem; }
.inline-widget-form input { min-width: 14rem; }
.inline-widget-choice { font-style: italic; }
/* The draft: undo, redo, discard, publish, always within reach at the bottom. */
.inline-dock { position: fixed; inset-inline: 0; bottom: 0; z-index: 190; margin: 0; padding: .55rem 1rem; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .4rem 1rem; border-top: 1px solid var(--line); background: var(--ground); color: var(--text); box-shadow: 0 -4px 18px rgb(0 0 0 / .12); }
.inline-dock p { margin: 0; font-size: .9rem; }
.inline-dock-state::before { content: ""; display: inline-block; width: .6rem; height: .6rem; margin-inline-end: .45rem; border-radius: 50%; background: #2e9e5b; }
.inline-dock-state.is-dirty::before { background: #d98a00; }
.inline-dock-buttons { display: flex; flex-wrap: wrap; gap: .4rem; }
.inline-dock-buttons button { padding: .35rem .8rem; font-size: .9rem; }
.inline-dock-buttons button[aria-disabled="true"] { opacity: .4; }
.inline-dock .inline-status { position: static; transform: none; padding: 0; box-shadow: none; background: none; }
.inline-dock .inline-status button { margin-inline-start: .5rem; padding: .2rem .6rem; font-size: .85rem; }
body.inline-has-dock { padding-bottom: 5rem; }
body.inline-settings-open .inline-dock { inset-inline-start: var(--inline-settings-width); }
/* Which language is edited, and with which rights. */
.inline-page-draft { flex-basis: 100%; order: 8; }
.inline-context { flex-basis: 100%; order: 9; display: flex; flex-wrap: wrap; gap: .3rem 1.5rem; font-size: .9rem; }
.inline-context a { margin-inline-start: .5rem; }
.inline-context small { margin-inline-start: .5rem; color: var(--muted, inherit); }
.inline-tag { display: inline-block; padding: .05rem .5rem; border: 1px solid var(--line); border-radius: 999px; font-size: .8rem; font-weight: 400; }
.inline-tag.is-off { opacity: .6; }
.inline-untranslated { padding: .6rem 1rem; border: 1px dashed var(--accent); border-radius: .5rem; }
/* The draft as visitors would see it, on a screen of another size. */
.inline-dock-preview { display: inline-flex; align-items: center; padding: .35rem .8rem; font-size: .9rem; color: var(--accent); }
.inline-preview { width: 100%; max-width: none; height: 100%; max-height: none; margin: 0; padding: 0; border: 0; background: #6b7280; color: var(--text); }
.inline-preview[open] { display: flex; flex-direction: column; }
.inline-preview-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: .5rem 1rem; background: var(--ground); }
.inline-preview-sizes { display: flex; flex-wrap: wrap; gap: .4rem; }
.inline-preview-sizes button { padding: .35rem .9rem; border: 1px solid var(--line); border-radius: 999px; background: none; color: var(--text); font: inherit; font-size: .9rem; box-shadow: none; cursor: pointer; }
.inline-preview-sizes button[aria-pressed="true"] { border-color: var(--accent); background: var(--accent); color: #fff; }
.inline-preview-stage { flex: 1; min-height: 0; padding: 1rem; overflow: auto; }
.inline-preview iframe { display: block; width: 100%; height: 100%; margin: 0 auto; border: 0; border-radius: .6rem; background: #fff; }
.inline-preview[data-size="phone"] iframe { width: 390px; max-height: 844px; }
.inline-preview[data-size="tablet"] iframe { width: 820px; max-height: 1180px; }
.inline-preview[data-size="laptop"] iframe { width: 1180px; }
/* Choosing a picture. */
.inline-pictures { width: min(56rem, 100% - 2rem); max-height: 85vh; padding: 1.25rem; border: 0; border-radius: var(--radius); background: var(--ground); color: var(--text); box-shadow: var(--shadow); }
.inline-pictures::backdrop { background: rgb(0 0 0 / .5); }
.inline-picture-upload { display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; margin: 0 0 1rem; }
.inline-picture-problem { margin: 0 0 .8rem; color: var(--error); }
.inline-picture-problem:empty { display: none; }
.inline-picture-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(8.5rem, 1fr)); gap: .6rem; }
.inline-picture-grid button { display: block; aspect-ratio: 4 / 3; padding: 0; overflow: hidden; border: 2px solid var(--line); border-radius: .5rem; background: var(--surface); color: var(--text); font: inherit; font-size: .9rem; cursor: pointer; }
.inline-picture-grid button:hover, .inline-picture-grid button:focus-visible, .inline-picture-grid button[aria-pressed="true"] { border-color: var(--accent); }
.inline-picture-grid img { width: 100%; height: 100%; margin: 0; border-radius: 0; object-fit: cover; }
.inline-picture-choice { margin: .5rem 0; text-align: center; }
.inline-picture-choice.is-empty { padding: 2.5rem 1rem; border: 2px dashed var(--accent); border-radius: .5rem; }
.inline-picture-choice[hidden], .inline-choice[hidden] { display: none; }
.inline-choice { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: center; margin: .5rem 0; }
.inline-choice select { width: auto; max-width: 100%; }
.inline-choice.is-empty { padding: 2rem 1rem; border: 2px dashed var(--accent); border-radius: .5rem; }
img.inline-picture { cursor: pointer; }
img.inline-picture:hover { outline: 2px dashed var(--accent); outline-offset: 3px; }
.inline-picture-pick { justify-self: start; margin-top: .3rem; padding: .3rem .8rem; font-size: .85rem; }
/* In the panel everything goes into the draft by itself. */
.inline-settings-panel .inline-settings-form > button[type="submit"] { display: none; }
CSS;

    public function __construct(private Settings $settings)
    {
    }

    public function isCustomized(): bool
    {
        return $this->settings->has(self::SETTING);
    }

    /** @return array{accent: string, ground: string, text: string, font: string, radius: int} */
    public function values(): array
    {
        $stored = json_decode($this->settings->get(self::SETTING), true);
        $stored = is_array($stored) ? $stored : [];

        $values = self::DEFAULTS;
        foreach (['accent', 'ground', 'text'] as $key) {
            if (isset($stored[$key]) && self::validColour((string) $stored[$key])) {
                $values[$key] = strtolower((string) $stored[$key]);
            }
        }
        if (isset($stored['font']) && isset(self::FONTS[$stored['font']])) {
            $values['font'] = (string) $stored['font'];
        }
        if (isset($stored['radius']) && is_numeric($stored['radius'])) {
            $values['radius'] = max(0, min(self::MAX_RADIUS, (int) $stored['radius']));
        }

        return $this->pageWidth($stored) + $values;
    }

    /**
     * Saves what an administrator sent. Anything not valid keeps the value it
     * had: a colour that is not a hex colour, an unknown font.
     *
     * @return list<string> the names of the values that were refused
     */
    public function save(array $input): array
    {
        $current = $this->values();
        $refused = [];
        $new = $current;

        foreach (['accent', 'ground', 'text'] as $key) {
            $value = trim((string) ($input[$key] ?? ''));
            if (self::validColour($value)) {
                $new[$key] = strtolower($value);
            } else {
                $refused[] = $key;
            }
        }
        $font = (string) ($input['font'] ?? '');
        if (isset(self::FONTS[$font])) {
            $new['font'] = $font;
        } else {
            $refused[] = 'font';
        }
        $radius = $input['radius'] ?? null;
        if (is_numeric($radius) && (int) $radius >= 0 && (int) $radius <= self::MAX_RADIUS) {
            $new['radius'] = (int) $radius;
        } else {
            $refused[] = 'radius';
        }
        // Not sent at all by a theme that has no use for it, or by an older export.
        if (isset($input['page_width'])) {
            $width = $this->pageWidth($input);
            if ($width !== [] && ($width['page_width'] !== 'boxed' || isset($width['page_width_size']))) {
                $new = $width + $new;
            } else {
                $refused[] = 'page_width';
            }
        }

        $this->settings->set(self::SETTING, (string) json_encode($new, JSON_THROW_ON_ERROR));

        return $refused;
    }

    /**
     * The page width in what was stored or sent; a size only together with its unit and within the limits.
     *
     * @return array{page_width?: string, page_width_size?: int, page_width_unit?: string}
     */
    private function pageWidth(array $input): array
    {
        if (!in_array($input['page_width'] ?? null, self::PAGE_WIDTHS, true)) {
            return [];
        }
        $width = ['page_width' => $input['page_width']];
        $size = $input['page_width_size'] ?? null;
        $unit = $input['page_width_unit'] ?? null;
        $limits = is_string($unit) ? self::PAGE_WIDTH_LIMITS[$unit] ?? null : null;
        if ($limits !== null && is_numeric($size) && (int) $size >= $limits[0] && (int) $size <= $limits[1]) {
            $width += ['page_width_size' => (int) $size, 'page_width_unit' => $unit];
        }

        return $width;
    }

    /** For a theme that says "page_width" in its theme.json: it reads --page-width, with its own width as the fallback. */
    private static function pageWidthCss(array $v): string
    {
        return match ($v['page_width']) {
            // A length, not "none": a theme may calculate with it.
            'full' => "    --page-width: 100vw;\n",
            // A share of the window (vw), not of whatever box the content stands in. On a small screen
            // it would leave no room to read, so there the page keeps all of it.
            'boxed' => '    --page-width: ' . ($v['page_width_unit'] === '%' ? "max({$v['page_width_size']}vw, 40rem)" : $v['page_width_size'] . 'px') . ";\n",
            default => '',
        };
    }

    /** Back to the design the theme ships with. */
    public function reset(): void
    {
        $this->settings->forget(self::SETTING);
    }

    /** The stylesheet for the current values. */
    public function css(): string
    {
        $v = $this->values();

        return ":root {\n    --font: " . self::FONTS[$v['font']] . ";\n    --radius: " . $v['radius'] . "px;\n" . self::pageWidthCss($v) . "}\n"
            . "@media (prefers-color-scheme: light) {\n    :root:not([data-theme=\"dark\"]) {\n" . $this->colours($v) . "    }\n}\n"
            . ":root[data-theme=\"light\"] {\n" . $this->colours($v) . "}\n"
            . $this->controls()
            . self::textFormatting()
            . self::LAYOUT_CSS;
    }

    /** A name for the stylesheet that changes with its content, so a new design is never served from a cache. */
    public function fileName(): string
    {
        return substr(sha1($this->css()), 0, 16) . '.css';
    }

    /**
     * Rules for the administration's own controls on the site (the edit link), so
     * that they look the same with every theme. Written once here, not per theme.
     */
    private function controls(): string
    {
        // !important on background/color: a theme's own, more specific
        // selector for its header/nav links (e.g. ".header-actions
        // a:not(.button)") would otherwise win on specificity alone,
        // regardless of this stylesheet loading last - seen for real with
        // a theme that styles every header link this way, turning the
        // white pencil an unreadable grey. This element is meant to look
        // the same on every theme by design (see this method's own doc
        // comment), so it must not be themeable at all.
        return ".edit-page { display: inline-flex; align-items: center; justify-content: center; width: 2.4rem; height: 2.4rem; border-radius: 50%; background: var(--accent, #1f5fbf) !important; color: #fff !important; box-shadow: 0 .25rem .9rem rgb(0 0 0 / .25); text-decoration: none; }\n"
            . ".edit-page:hover, .edit-page:focus-visible { filter: brightness(1.15); color: #fff !important; }\n"
            . ".edit-page svg { width: 1.15rem; height: 1.15rem; }\n"
            . self::EDITING_CSS
            . self::SIGN_IN_AS_CSS;
    }

    private function colours(array $v): string
    {
        return "        --accent: {$v['accent']};\n        --ground: {$v['ground']};\n        --text: {$v['text']};\n";
    }

    private static function validColour(string $value): bool
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1;
    }

    /**
     * The classes HtmlSanitizer::SPAN_CLASSES lets a formatted span keep,
     * written once here - every theme already loads this stylesheet, so
     * none of them need their own copy of these rules.
     */
    private static function textFormatting(): string
    {
        $css = '';
        foreach (self::FONTS as $key => $stack) {
            $css .= ".text-font-{$key} { font-family: {$stack}; }\n";
        }
        foreach (['sm' => '.85em', 'md' => '1em', 'lg' => '1.25em', 'xl' => '1.6em'] as $key => $size) {
            $css .= ".text-size-{$key} { font-size: {$size}; }\n";
        }

        return $css;
    }
}
