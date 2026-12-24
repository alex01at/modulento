<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Content\BlockSettings;
use Modulento\Core\Content\CustomMenu;
use Modulento\Core\Support\Session;

/**
 * The editor of the site's main (header) menu: the operator's own entries,
 * together with the built-in catalogue/requests links and whatever an
 * installed extension adds with Registrar::navigation() - those "locked"
 * entries can be relabelled, reordered and switched off here just like a
 * custom one, but their target page is fixed and they cannot be removed.
 * One form holds every entry; the buttons next to one (move, remove) and
 * "add" save the form first, then do their step - the same pattern
 * AdminHomeController uses for the home page's own blocks. Dragging an
 * entry to a new place (menu.js) is the one action that does not go
 * through that form - see reorder().
 */
final class AdminMenuController extends Controller
{
    public function index(array $params): void
    {
        $app = $this->app;

        $this->render('@admin/menu_edit.twig', [
            'locale' => $app->translator->locale(),
            'default_locale' => $app->locales->default(),
            'items' => $app->customMenu->items($app),
            'anchors' => $this->anchors(),
        ]);
    }

    /**
     * The places on the site's pages an entry can lead to: every anchor given
     * to a block of the published home page or a published content page.
     *
     * @return list<array{path: string, page: string}>
     */
    private function anchors(): array
    {
        $app = $this->app;
        $extra = $app->pageBlockTypes();
        $anchors = [];
        $collect = function (array $blocks, string $path, string $page) use (&$anchors): void {
            foreach ($blocks as $block) {
                $anchor = BlockSettings::cleanAnchor($block['settings']['anchor'] ?? '');
                if ($anchor !== '' && $block['enabled']) {
                    $anchors[] = ['path' => $path . '#' . $anchor, 'page' => $page];
                }
            }
        };

        $collect($app->homeLayout->blocks($extra), '/', $this->trans('core.admin.menu.home'));
        $locale = $app->locales->default();
        foreach ($app->pages->all() as $id => $page) {
            $text = $page['translations'][$locale] ?? null;
            if ($page['status'] === 'published' && $text !== null) {
                $collect($app->pages->blocksFor($id, $extra), '/' . $text['slug'], $text['title']);
            }
        }

        return $anchors;
    }

    public function save(array $params): void
    {
        $app = $this->app;
        $menu = $app->customMenu;
        $items = $this->fromForm($menu->items($app));
        $action = (string) ($_POST['action'] ?? 'save');

        if ($action === 'add') {
            $items[] = CustomMenu::newItem();
        } elseif (preg_match('/^(up|down|delete):([a-zA-Z0-9_.-]{1,80})$/', $action, $match) === 1) {
            $items = $this->step($items, $match[1], $match[2]);
        }

        $menu->save($items);
        Session::flash('success', $this->trans($action === 'save' ? 'core.menu.saved' : 'core.menu.changed'));
        $this->redirect($this->safeReturn('/admin/menu'));
    }

    /**
     * The stored entries with the values of the form on them. An entry the
     * form does not know (added elsewhere meanwhile) is kept as it is. A
     * locked entry's path cannot be changed from the form, whatever it sends.
     *
     * @param list<array<string, mixed>> $stored
     * @return list<array<string, mixed>>
     */
    private function fromForm(array $stored): array
    {
        $posted = is_array($_POST['items'] ?? null) ? $_POST['items'] : [];
        $locale = $this->app->translator->locale();
        $items = [];

        foreach ($stored as $item) {
            $id = $item['id'];
            if (!isset($posted[$id]) || !is_array($posted[$id])) {
                $items[] = $item;
                continue;
            }
            $input = $posted[$id];

            // Only the language the administration is in is edited here; the labels of the others stay.
            $texts = $item['texts'];
            $label = is_string($input['label'] ?? null) ? $input['label'] : '';
            $texts[$locale]['label'] = CustomMenu::cleanLabel($label);

            if ($item['locked']) {
                $path = $item['path'];
            } else {
                $path = is_string($input['path'] ?? null) ? trim($input['path']) : '';
                // "#contact" alone is an anchor on the home page.
                $path = str_starts_with($path, '#') ? '/' . $path : $path;
                $path = CustomMenu::validPath($path) ? $path : '';
            }

            $items[] = [
                'id' => $id,
                'locked' => $item['locked'],
                'enabled' => isset($input['enabled']),
                'path' => $path,
                'new_tab' => isset($input['new_tab']),
                'texts' => $texts,
            ];
        }

        return $items;
    }

    /**
     * The whole list in the order dragged on the page - the only thing
     * drag and drop ever changes; a label, path or enabled box someone
     * was mid-way editing is untouched, since this never looks at the
     * rest of the form. An id the request does not name (a stale page,
     * or a fixed entry that appeared since) keeps its place at the end.
     */
    public function reorder(array $params): void
    {
        $menu = $this->app->customMenu;
        $byId = [];
        foreach ($menu->items($this->app) as $item) {
            $byId[$item['id']] = $item;
        }

        $order = is_array($_POST['order'] ?? null) ? $_POST['order'] : [];
        $items = [];
        foreach ($order as $id) {
            if (is_string($id) && isset($byId[$id])) {
                $items[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        foreach ($byId as $leftover) {
            $items[] = $leftover;
        }

        $menu->save($items);
        $this->json(['ok' => true]);
    }

    /**
     * Moves an entry one place up or down, or removes it - "delete" is
     * refused for a locked entry, since it has no form of its own to
     * switch it off other than the "enabled" box.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function step(array $items, string $direction, string $id): array
    {
        $index = null;
        foreach ($items as $i => $item) {
            if ($item['id'] === $id) {
                $index = $i;
            }
        }
        if ($index === null) {
            return $items;
        }

        if ($direction === 'delete') {
            if ($items[$index]['locked'] ?? false) {
                return $items;
            }
            array_splice($items, $index, 1);
        } else {
            $target = $direction === 'up' ? $index - 1 : $index + 1;
            if ($target >= 0 && $target < count($items)) {
                [$items[$index], $items[$target]] = [$items[$target], $items[$index]];
            }
        }

        return $items;
    }
}
