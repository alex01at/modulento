<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Closure;
use Modulento\Core\App;
use Throwable;

/**
 * What the administration shows about itself: key figures, on the dashboard
 * (/admin) and above the section they belong to, and on the page of a
 * section (/admin/section/{id}) every menu entry the account may open as a
 * card, in coloured groups. The cards come from the administration's menu itself, so an entry
 * is there exactly once and only if its permission and its feature allow it;
 * what is registered here merely adds to an entry (description, badge, group).
 *
 * The closures run only when their page is shown, and one that fails is
 * logged and left out - a figure must never take the administration down.
 */
final class AdminOverview
{
    /** Names of the colours admin.css knows (.accent-*); never a colour value, the CSP forbids inline styles. */
    public const ACCENTS = ['blue', 'green', 'indigo', 'violet', 'orange', 'teal', 'grey'];
    public const TONES = ['neutral', 'info', 'success', 'warning', 'error'];

    /** The menu's own sections, in the order of the page; "help" joins "system". */
    private const CORE_GROUPS = [
        'content' => 'blue', 'marketplace' => 'green', 'moderation' => 'orange',
        'people' => 'indigo', 'more' => 'violet', 'system' => 'grey',
    ];

    private const PLAIN = ['description' => null, 'badge' => null, 'group' => null, 'label_key' => null];

    /** @var array<string, array{label_key: string, accent: string}> */
    private array $groups = [];
    /** @var array<string, array{description: string|Closure|null, badge: ?Closure, group: ?string, label_key: ?string}> */
    private array $cards = [];
    /** @var array<string, array{icon: ?string, path: string, permission: string, data: Closure}> */
    private array $figures = [];

    public function addGroup(string $id, string $labelKey, string $accent): void
    {
        $this->groups[$id] = ['label_key' => $labelKey, 'accent' => in_array($accent, self::ACCENTS, true) ? $accent : 'grey'];
    }

    /** A later call for the same path only replaces what it gives; the rest stays. */
    public function addCard(string $path, string|Closure|null $description = null, ?Closure $badge = null, ?string $group = null, ?string $labelKey = null): void
    {
        $known = $this->cards[$path] ?? self::PLAIN;
        // To the end, so that the cards of a group follow the order of the last calls.
        unset($this->cards[$path]);
        $this->cards[$path] = [
            'description' => $description ?? $known['description'],
            'badge' => $badge ?? $known['badge'],
            'group' => $group ?? $known['group'],
            'label_key' => $labelKey ?? $known['label_key'],
        ];
    }

    public function addFigure(string $id, ?string $icon, string $path, string $permission, Closure $data): void
    {
        $this->figures[$id] = ['icon' => $icon, 'path' => $path, 'permission' => $permission, 'data' => $data];
    }

    /**
     * The core's own figures stand in only while no extension has any to
     * show: what counts on a club's or a shop's dashboard is its own.
     *
     * @param ?string $section only the figures that lead into this section of the menu
     * @return list<array{icon: ?string, path: string, text: string, value: ?string, caption: ?string}>
     */
    public function figures(App $app, ?string $section = null): array
    {
        $paths = $section !== null ? array_column($this->entries($app, $section), 'path') : null;
        $own = $core = [];
        foreach ($this->figures as $id => $figure) {
            $isCore = str_starts_with($id, 'core.');
            if (($isCore && $own !== []) || !$app->auth->can($figure['permission'])) {
                continue;
            }
            $text = $this->text($app, $id, $figure['data']);
            if ($text !== null) {
                $entry = ['icon' => $figure['icon'], 'path' => $figure['path'], 'text' => $text['text'], 'value' => $text['value'], 'caption' => $text['caption']];
                $isCore ? $core[] = $entry : $own[] = $entry;
            }
        }

        return array_values(array_filter($own !== [] ? $own : $core, fn (array $entry) => $paths === null || in_array($entry['path'], $paths, true)));
    }

    /**
     * The menu entries the account may open, each path once.
     *
     * @return array<string, array<string, mixed>> path => entry
     */
    private function entries(App $app, ?string $section): array
    {
        $items = [];
        foreach ($app->adminMenu() as $item) {
            if (($section === null || $item['group'] === $section) && $app->auth->can($item['permission'])) {
                $items[$item['path']] ??= $item;
            }
        }

        return $items;
    }

    /**
     * @param ?string $section only the entries of this section of the menu;
     *        whatever group their cards are in - an app may well put its own
     *        settings under "system"
     * @return list<array{id: string, label: string, accent: string,
     *     cards: list<array{path: string, icon: ?string, label: string, description: ?string, badge: ?array{text: string, tone: string}}>}>
     */
    public function groups(App $app, ?string $section = null): array
    {
        $labels = $app->adminMenuGroupLabels();
        $groups = [];
        foreach ($this->groups as $id => $group) {
            $groups[$id] = ['id' => $id, 'label' => $app->translator->trans($group['label_key']), 'accent' => $group['accent'], 'cards' => []];
        }
        foreach (self::CORE_GROUPS as $id => $accent) {
            $groups[$id] = ['id' => $id, 'label' => $app->translator->trans($labels[$id] ?? ($id === 'system' ? 'core.admin.overview.system' : 'core.admin.group.' . $id)), 'accent' => $accent, 'cards' => []];
        }

        $items = $this->entries($app, $section);
        // First the entries somebody placed, in that order; then the rest as in the menu.
        $placed = array_keys(array_filter($this->cards, fn (array $card) => isset($groups[$card['group'] ?? ''])));
        $order = array_unique([...array_values(array_intersect($placed, array_keys($items))), ...array_keys($items)]);

        foreach ($order as $path) {
            $item = $items[$path];
            $card = $this->cards[$path] ?? self::PLAIN;
            $group = isset($groups[$card['group'] ?? '']) ? $card['group'] : ($item['group'] === 'help' ? 'system' : $item['group']);
            $description = $card['description'];
            $groups[$group]['cards'][] = [
                'path' => $path,
                'icon' => $item['icon'],
                'label' => $app->translator->trans($card['label_key'] ?? $item['label_key']),
                'description' => is_string($description)
                    ? $app->translator->trans($description)
                    : ($description !== null ? $this->text($app, $path, $description)['text'] ?? null : null),
                'badge' => $card['badge'] !== null ? $this->text($app, $path, $card['badge']) : null,
            ];
        }

        $groups = array_filter($groups, fn (array $group) => $group['cards'] !== []);
        // Beside the groups of an app, what is left over would carry the
        // title of the whole page once more.
        if ($section !== null && isset($groups[$section]) && count($groups) > 1) {
            $groups[$section]['label'] = $app->translator->trans('core.admin.group.more');
        }

        return array_values($groups);
    }

    /** @return array{text: string, tone: string, value: ?string, caption: ?string}|null */
    private function text(App $app, string $id, Closure $data): ?array
    {
        try {
            $result = $data($app);
            if (!is_array($result) || !isset($result['label_key'])) {
                return null;
            }
            $tone = $result['tone'] ?? 'neutral';

            return [
                'text' => $app->translator->trans($result['label_key'], $result['replace'] ?? []),
                'tone' => in_array($tone, self::TONES, true) ? $tone : 'neutral',
                // Number and caption apart, for the large tiles of the dashboard.
                'value' => isset($result['value'], $result['caption_key']) ? (string) $result['value'] : null,
                'caption' => isset($result['value'], $result['caption_key']) ? $app->translator->trans($result['caption_key']) : null,
            ];
        } catch (Throwable $e) {
            error_log('Admin overview, ' . $id . ': ' . $e->getMessage());

            return null;
        }
    }
}
