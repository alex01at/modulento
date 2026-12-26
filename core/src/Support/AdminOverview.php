<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Closure;
use Modulento\Core\App;
use Throwable;

/**
 * The overview at the top of the admin dashboard (/admin): a bar of key
 * figures, and every menu entry the account may open as a card, in coloured
 * groups. The cards come from the administration's menu itself, so an entry
 * is there exactly once and only if its permission and its feature allow it;
 * what is registered here merely adds to an entry (description, badge, group).
 *
 * The closures run only when the dashboard is shown, and one that fails is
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
     * @return list<array{icon: ?string, path: string, text: string}>
     */
    public function figures(App $app): array
    {
        $own = $core = [];
        foreach ($this->figures as $id => $figure) {
            $isCore = str_starts_with($id, 'core.');
            if (($isCore && $own !== []) || !$app->auth->can($figure['permission'])) {
                continue;
            }
            $text = $this->text($app, $id, $figure['data']);
            if ($text !== null) {
                $entry = ['icon' => $figure['icon'], 'path' => $figure['path'], 'text' => $text['text']];
                $isCore ? $core[] = $entry : $own[] = $entry;
            }
        }

        return $own !== [] ? $own : $core;
    }

    /**
     * @return list<array{id: string, label: string, accent: string,
     *     cards: list<array{path: string, icon: ?string, label: string, description: ?string, badge: ?array{text: string, tone: string}}>}>
     */
    public function groups(App $app): array
    {
        $labels = $app->adminMenuGroupLabels();
        $groups = [];
        foreach ($this->groups as $id => $group) {
            $groups[$id] = ['id' => $id, 'label' => $app->translator->trans($group['label_key']), 'accent' => $group['accent'], 'cards' => []];
        }
        foreach (self::CORE_GROUPS as $id => $accent) {
            $groups[$id] = ['id' => $id, 'label' => $app->translator->trans($labels[$id] ?? ($id === 'system' ? 'core.admin.overview.system' : 'core.admin.group.' . $id)), 'accent' => $accent, 'cards' => []];
        }

        $items = [];
        foreach ($app->adminMenu() as $item) {
            if ($app->auth->can($item['permission'])) {
                $items[$item['path']] ??= $item;
            }
        }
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

        return array_values(array_filter($groups, fn (array $group) => $group['cards'] !== []));
    }

    /** @return array{text: string, tone: string}|null */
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
            ];
        } catch (Throwable $e) {
            error_log('Admin overview, ' . $id . ': ' . $e->getMessage());

            return null;
        }
    }
}
