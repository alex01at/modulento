<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Content\BlockSettings;
use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Media\Library;
use Modulento\Core\Support\Session;

/**
 * The editor of the home page. One form holds every block; the buttons next
 * to a block (move, remove) and "add" save the form first, then do their step.
 */
final class AdminHomeController extends Controller
{
    public function index(array $params): void
    {
        $app = $this->app;
        $layout = $app->homeLayout;

        $extra = $app->pageBlockTypes();
        $this->render('@admin/home_edit.twig', [
            'locale' => $app->translator->locale(),
            'default_locale' => $app->locales->default(),
            'blocks' => $this->blocksForForm($layout->blocks($extra), $extra),
            'types' => HomeLayout::typeLabels($extra),
            'fields' => HomeLayout::textFields($extra),
            'pictures' => array_map(fn (array $row) => ['url' => Library::url($row['file']), 'title' => $row['title']],
                $app->media->list(1, 200)['rows']),
            'customized' => $layout->isCustomized(),
        ]);
    }

    public function save(array $params): void
    {
        $layout = $this->app->homeLayout;
        $extra = $this->app->pageBlockTypes();
        $blocks = $this->fromForm($layout->blocks($extra), $extra);
        $action = (string) ($_POST['action'] ?? 'save');

        if ($action === 'reset') {
            $layout->reset();
            Session::flash('success', $this->trans('core.home.reset_done'));
            $this->redirect($this->safeReturn('/admin/home'));
            return;
        }

        if ($action === 'add') {
            $type = (string) ($_POST['add_type'] ?? '');
            if (in_array($type, HomeLayout::types($extra), true)) {
                $blocks[] = HomeLayout::insertAfter([], 'start', $type)[0];
            }
        } elseif (preg_match('/^insert:([a-z0-9-]{1,32})$/', $action, $match) === 1) {
            $choice = (string) ($_POST['add_type'] ?? '');
            if (str_starts_with($choice, 'widget:')) {
                $widget = $this->app->widgets->block(substr($choice, 7));
                if ($widget !== null) {
                    $blocks = HomeLayout::placeAfter($blocks, $match[1], $widget);
                }
            } elseif (in_array($choice, HomeLayout::types($extra), true)) {
                $blocks = HomeLayout::insertAfter($blocks, $match[1], $choice, BlockSettings::widthAfter($blocks, $match[1]));
            }
        } elseif (preg_match('/^savewidget:([a-z0-9-]{1,32})$/', $action, $match) === 1) {
            $this->keepAsWidget($blocks, $match[1]);
        } elseif (preg_match('/^removewidget:([a-z0-9]{1,16})$/', $action, $match) === 1) {
            $this->app->widgets->removeOwn($match[1]);
            Session::flash('success', $this->trans('core.widget.removed'));
        } elseif (preg_match('/^(up|down|delete|toggle|duplicate):([a-z0-9-]{1,32})$/', $action, $match) === 1) {
            $blocks = $this->step($blocks, $match[1], $match[2]);
        }

        if (count($blocks) > HomeLayout::MAX_BLOCKS) {
            Session::flash('error', $this->trans('core.home.limit', ['max' => (string) HomeLayout::MAX_BLOCKS]));
            $this->redirect($this->safeReturn('/admin/home'));
            return;
        }

        $layout->save($blocks, $extra);
        // A widget step has its own message, set above.
        if (!str_contains($action, 'widget')) {
            Session::flash('success', $this->trans($action === 'save' ? 'core.home.saved' : 'core.home.changed'));
        }
        $this->redirect($this->safeReturn('/admin/home'));
    }

    /** @param list<array<string, mixed>> $blocks */
    private function keepAsWidget(array $blocks, string $id): void
    {
        foreach ($blocks as $block) {
            if ($block['id'] === $id) {
                $saved = $this->app->widgets->saveOwn((string) ($_POST['widget_name'] ?? ''), $block);
                Session::flash($saved ? 'success' : 'error', $this->trans($saved ? 'core.widget.saved' : 'core.widget.invalid_name'));

                return;
            }
        }
    }

    /** @param list<array<string, mixed>> $blocks */
    private function blocksForForm(array $blocks, array $extra): array
    {
        $labels = HomeLayout::typeLabels($extra);

        return array_map(fn (array $block) => $block + ['label_key' => $labels[$block['type']] ?? ('core.home.type.' . $block['type'])], $blocks);
    }

    /**
     * The stored blocks with the values of the form on them. A block that the
     * form does not know (added elsewhere meanwhile) is kept as it is.
     *
     * @param list<array<string, mixed>> $stored
     * @return list<array<string, mixed>>
     */
    private function fromForm(array $stored, array $extra): array
    {
        $posted = is_array($_POST['blocks'] ?? null) ? $_POST['blocks'] : [];
        $blocks = [];

        foreach ($stored as $block) {
            $id = $block['id'];
            if (!isset($posted[$id]) || !is_array($posted[$id])) {
                $blocks[] = $block;
                continue;
            }
            $input = $posted[$id];
            $type = $block['type'];
            // A form on the page itself holds only a part of the block (its texts, or its
            // settings) and says so: what it does not send stays as it is stored. In the
            // full form a missing field means "empty" or "off".
            $partial = isset($input['partial']);

            // Only the language the administration is in is edited here; the texts of the others stay.
            $locale = $this->app->translator->locale();
            $texts = $block['texts'];
            foreach (HomeLayout::textFields($extra)[$type] as $field) {
                $value = $input['texts'][$locale][$field] ?? null;
                if ($partial && !is_string($value)) {
                    continue;
                }
                $texts[$locale][$field] = HomeLayout::clean($type, $field, is_string($value) ? $value : '');
            }

            $blocks[] = [
                'id' => $id,
                'type' => $type,
                'enabled' => $partial ? $block['enabled'] : isset($input['enabled']),
                'texts' => $texts,
                'settings' => $partial && !isset($input['settings'])
                    ? $block['settings']
                    : BlockSettings::clean($type, (array) ($input['settings'] ?? [])),
            ];
        }

        return $blocks;
    }

    /**
     * Moves a block one place up or down, or removes it.
     *
     * @param list<array<string, mixed>> $blocks
     * @return list<array<string, mixed>>
     */
    private function step(array $blocks, string $direction, string $id): array
    {
        $index = null;
        foreach ($blocks as $i => $block) {
            if ($block['id'] === $id) {
                $index = $i;
            }
        }
        if ($index === null) {
            return $blocks;
        }

        if ($direction === 'duplicate') {
            return HomeLayout::duplicateAfter($blocks, $id);
        }

        if ($direction === 'toggle') {
            $blocks[$index]['enabled'] = !$blocks[$index]['enabled'];

            return $blocks;
        }

        if ($direction === 'delete') {
            array_splice($blocks, $index, 1);
        } else {
            $target = $direction === 'up' ? $index - 1 : $index + 1;
            if ($target >= 0 && $target < count($blocks)) {
                [$blocks[$index], $blocks[$target]] = [$blocks[$target], $blocks[$index]];
            }
        }

        return $blocks;
    }

    /** The order of the blocks as dragged on the page, with JavaScript. */
    public function order(array $params): void
    {
        $app = $this->app;
        $data = json_decode((string) file_get_contents('php://input'), true);
        $ids = is_array($data) && is_array($data['order'] ?? null) ? $data['order'] : null;
        if ($ids === null || array_filter($ids, fn ($id) => !is_string($id) || preg_match('/^[a-z0-9-]{1,32}$/', $id) !== 1) !== []) {
            $this->json(['ok' => false], 422);
            return;
        }

        $extra = $app->pageBlockTypes();
        $blocks = HomeLayout::ordered($app->homeLayout->blocks($extra), $ids);
        $app->homeLayout->save(BlockSettings::withWidths($blocks, $data['widths'] ?? null), $extra);
        $this->json(['ok' => true]);
    }

    /** A block added or inserted from the page itself, with JavaScript: its rendered fragment comes back. */
    public function add(array $params): void
    {
        $app = $this->app;
        $extra = $app->pageBlockTypes();
        $data = json_decode((string) file_get_contents('php://input'), true);
        $after = is_array($data) && is_string($data['after'] ?? null) ? $data['after'] : '';
        $choice = is_array($data) && is_string($data['add_type'] ?? null) ? $data['add_type'] : '';
        if (!preg_match('/^(start|end|[a-z0-9-]{1,32})$/', $after)) {
            $this->json(['ok' => false], 422);
            return;
        }

        $blocks = $app->homeLayout->blocks($extra);
        $before = array_column($blocks, 'id');

        if (str_starts_with($choice, 'widget:')) {
            $widget = $app->widgets->block(substr($choice, 7));
            if ($widget === null) {
                $this->json(['ok' => false], 422);
                return;
            }
            $newId = $widget['id'];
            $blocks = HomeLayout::placeAfter($blocks, $after, $widget);
        } elseif (in_array($choice, HomeLayout::types($extra), true)) {
            $blocks = HomeLayout::insertAfter($blocks, $after, $choice, BlockSettings::widthAfter($blocks, $after));
            $newId = array_values(array_diff(array_column($blocks, 'id'), $before))[0] ?? null;
        } else {
            $this->json(['ok' => false], 422);
            return;
        }

        // Inserted beside another block, the page says how the row is divided from now on.
        if (is_string($data['width'] ?? null)) {
            $blocks = BlockSettings::withWidths($blocks, [$newId => $data['width']]);
        }
        $blocks = BlockSettings::withWidths($blocks, $data['widths'] ?? null);

        if (count($blocks) > HomeLayout::MAX_BLOCKS) {
            $this->json(['ok' => false, 'error' => $this->trans('core.home.limit', ['max' => (string) HomeLayout::MAX_BLOCKS])], 422);
            return;
        }

        $app->homeLayout->save($blocks, $extra);
        $html = $this->renderBlock($newId, $extra, $this->safePath(is_array($data) ? ($data['return'] ?? null) : null, '/?edit=1'));
        if ($html === null) {
            $this->json(['ok' => false], 422);
            return;
        }
        $this->json(['ok' => true, 'id' => $newId, 'html' => $html, 'design_url' => $app->designUrl()]);
    }

    /** A block removed from the page itself, with JavaScript. */
    public function delete(array $params): void
    {
        $app = $this->app;
        $extra = $app->pageBlockTypes();
        $data = json_decode((string) file_get_contents('php://input'), true);
        $id = is_array($data) && is_string($data['block'] ?? null) ? $data['block'] : '';

        $blocks = $app->homeLayout->blocks($extra);
        $index = null;
        foreach ($blocks as $i => $block) {
            if ($block['id'] === $id) {
                $index = $i;
            }
        }
        if ($index === null) {
            $this->json(['ok' => false], 422);
            return;
        }

        array_splice($blocks, $index, 1);
        $app->homeLayout->save($blocks, $extra);
        $this->json(['ok' => true]);
    }

    /** A block's settings saved from the left-side panel, with JavaScript: the cleaned values come back. */
    public function settings(array $params): void
    {
        $app = $this->app;
        $extra = $app->pageBlockTypes();
        $data = json_decode((string) file_get_contents('php://input'), true);
        $id = is_array($data) && is_string($data['block'] ?? null) ? $data['block'] : '';
        $input = is_array($data) && is_array($data['settings'] ?? null) ? $data['settings'] : [];

        $blocks = $app->homeLayout->blocks($extra);
        $index = null;
        foreach ($blocks as $i => $block) {
            if ($block['id'] === $id) {
                $index = $i;
            }
        }
        if ($index === null) {
            $this->json(['ok' => false], 422);
            return;
        }

        $settings = BlockSettings::clean($blocks[$index]['type'], $input);
        $blocks[$index]['settings'] = $settings;
        $app->homeLayout->save($blocks, $extra);
        // The design stylesheet's name just changed - handed back so the
        // already-open page can swap its own <link> without a reload.
        $this->json(['ok' => true, 'settings' => $settings, 'design_url' => $app->designUrl()]);
    }

    /**
     * A live preview of settings not yet saved: the whole design stylesheet with
     * this one block's draft settings in place of the stored ones. The page loads
     * it instead of the real one while the panel is open - as an addition it could
     * only show what a setting adds, never that one was switched off. Nothing is
     * written to the database.
     */
    public function previewCss(array $params): void
    {
        $app = $this->app;
        $extra = $app->pageBlockTypes();
        $blocks = $app->homeLayout->blocks($extra);
        $id = (string) ($_GET['block'] ?? '');
        $index = null;
        foreach ($blocks as $i => $block) {
            if ($block['id'] === $id) {
                $index = $i;
            }
        }

        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: no-store');
        if ($index === null) {
            http_response_code(404);
            return;
        }

        $blocks[$index]['settings'] = BlockSettings::clean($blocks[$index]['type'], is_array($_GET['settings'] ?? null) ? $_GET['settings'] : []);
        echo $app->designCss($blocks);
    }

    /** The rendered inline fragment of one block of the home page, or null if it is not there (e.g. MAX_BLOCKS). */
    private function renderBlock(?string $id, array $extra, string $returnPath): ?string
    {
        if ($id === null) {
            return null;
        }
        $app = $this->app;
        $translator = $app->translator;
        $view = $app->homeLayout->view($translator->locale(), $app->locales->default(), fn (string $key, array $params = []) => $translator->trans($key, $params), $app->siteName(), true, $extra);
        foreach ($view as $block) {
            if ($block['id'] === $id) {
                return $app->view()->render('@admin/inline/_block.twig', [
                    'block' => $block,
                    'page_path' => '/admin/home',
                    'partial' => $block['template'],
                    'fields' => HomeLayout::textFields($extra)[$block['type']] ?? [],
                    'label_key' => $block['label_key'],
                    'deletable' => true,
                    'add_types' => HomeLayout::typeLabels($extra),
                    'return_path' => $returnPath,
                ]);
            }
        }

        return null;
    }

    /** A text field saved from the page itself, with JavaScript: the cleaned value comes back. */
    public function field(array $params): void
    {
        $app = $this->app;
        $data = json_decode((string) file_get_contents('php://input'), true);
        $locale = is_array($data) && is_string($data['locale'] ?? null) ? $data['locale'] : '';
        if (!is_array($data) || !$app->locales->isEnabled($locale) || !is_string($data['block'] ?? null)
            || !is_string($data['field'] ?? null) || !is_string($data['value'] ?? null)) {
            $this->json(['ok' => false], 422);
            return;
        }

        $clean = $app->homeLayout->setField($data['block'], $locale, $data['field'], $data['value'], $app->pageBlockTypes());
        if ($clean === null) {
            $this->json(['ok' => false], 422);
            return;
        }
        $this->json(['ok' => true, 'value' => $clean]);
    }
}
