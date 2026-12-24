<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Content\OfferLayout;
use Modulento\Core\Support\Session;

/** The editor of the offer page: which parts show, in which order, and the texts of free text blocks. */
final class AdminOfferPageController extends Controller
{
    public function index(array $params): void
    {
        $this->render('@admin/offer_page_edit.twig', [
            'blocks' => array_map(fn (array $block) => $block + ['label_key' => 'core.offer_page.type.' . $block['type']], $this->app->offerLayout->blocks()),
            'locale' => $this->app->translator->locale(),
            'default_locale' => $this->app->locales->default(),
            'customized' => $this->app->offerLayout->isCustomized(),
        ]);
    }

    public function save(array $params): void
    {
        $layout = $this->app->offerLayout;
        $blocks = $this->fromForm($layout->blocks());
        $action = (string) ($_POST['action'] ?? 'save');

        if ($action === 'reset') {
            $layout->reset();
            Session::flash('success', $this->trans('core.offer_page.reset_done'));
        } else {
            if ($action === 'add') {
                $blocks[] = HomeLayout::newBlock('text');
            } elseif (preg_match('/^insert:([a-z0-9-]{1,32})$/', $action, $match) === 1) {
                $choice = (string) ($_POST['add_type'] ?? 'text');
                if (str_starts_with($choice, 'widget:')) {
                    // A widget on the offer page is a text block; the other kinds are not offered here.
                    $widget = $this->app->widgets->block(substr($choice, 7));
                    if ($widget !== null && $widget['type'] === 'text') {
                        $blocks = HomeLayout::placeAfter($blocks, $match[1], $widget);
                    }
                } else {
                    $blocks = HomeLayout::insertAfter($blocks, $match[1], 'text');
                }
            } elseif (preg_match('/^savewidget:([a-z0-9-]{1,32})$/', $action, $match) === 1) {
                foreach ($blocks as $block) {
                    if ($block['id'] === $match[1] && $block['type'] === 'text') {
                        $saved = $this->app->widgets->saveOwn((string) ($_POST['widget_name'] ?? ''), $block);
                        Session::flash($saved ? 'success' : 'error', $this->trans($saved ? 'core.widget.saved' : 'core.widget.invalid_name'));
                    }
                }
            } elseif (preg_match('/^removewidget:([a-z0-9]{1,16})$/', $action, $match) === 1) {
                $this->app->widgets->removeOwn($match[1]);
                Session::flash('success', $this->trans('core.widget.removed'));
            } elseif (preg_match('/^(up|down|delete|toggle|duplicate):([a-z0-9-]{1,32})$/', $action, $match) === 1) {
                $blocks = $this->step($blocks, $match[1], $match[2]);
            }
            if (count($blocks) > HomeLayout::MAX_BLOCKS) {
                Session::flash('error', $this->trans('core.home.limit', ['max' => (string) HomeLayout::MAX_BLOCKS]));
                $this->redirect($this->safeReturn('/admin/offer-page'));
                return;
            }

            $layout->save($blocks);
            if (!str_contains($action, 'widget')) {
                Session::flash('success', $this->trans($action === 'save' ? 'core.offer_page.saved' : 'core.offer_page.changed'));
            }
        }

        $this->redirect($this->safeReturn('/admin/offer-page'));
    }

    /** A text block added or inserted from the page itself, with JavaScript: its rendered fragment comes back. */
    public function add(array $params): void
    {
        $app = $this->app;
        $data = json_decode((string) file_get_contents('php://input'), true);
        $after = is_array($data) && is_string($data['after'] ?? null) ? $data['after'] : '';
        $choice = is_array($data) && is_string($data['add_type'] ?? null) ? $data['add_type'] : '';
        if (!preg_match('/^(start|end|[a-z0-9-]{1,32})$/', $after)) {
            $this->json(['ok' => false], 422);
            return;
        }

        $blocks = $app->offerLayout->blocks();
        $before = array_column($blocks, 'id');

        if (str_starts_with($choice, 'widget:')) {
            $widget = $app->widgets->block(substr($choice, 7));
            if ($widget === null || $widget['type'] !== 'text') {
                $this->json(['ok' => false], 422);
                return;
            }
            $newId = $widget['id'];
            $blocks = HomeLayout::placeAfter($blocks, $after, $widget);
        } elseif ($choice === 'text') {
            $blocks = HomeLayout::insertAfter($blocks, $after, 'text');
            $newId = array_values(array_diff(array_column($blocks, 'id'), $before))[0] ?? null;
        } else {
            $this->json(['ok' => false], 422);
            return;
        }

        if (count($blocks) > HomeLayout::MAX_BLOCKS) {
            $this->json(['ok' => false, 'error' => $this->trans('core.home.limit', ['max' => (string) HomeLayout::MAX_BLOCKS])], 422);
            return;
        }

        $app->offerLayout->save($blocks);
        $html = $this->renderBlock($newId, $this->safePath(is_array($data) ? ($data['return'] ?? null) : null, '/admin/offer-page'));
        if ($html === null) {
            $this->json(['ok' => false], 422);
            return;
        }
        $this->json(['ok' => true, 'id' => $newId, 'html' => $html]);
    }

    /** A text block removed from the page itself, with JavaScript - the core's own parts can only be hidden. */
    public function delete(array $params): void
    {
        $app = $this->app;
        $data = json_decode((string) file_get_contents('php://input'), true);
        $id = is_array($data) && is_string($data['block'] ?? null) ? $data['block'] : '';

        $blocks = $app->offerLayout->blocks();
        $index = null;
        foreach ($blocks as $i => $block) {
            if ($block['id'] === $id) {
                $index = $i;
            }
        }
        if ($index === null || $blocks[$index]['type'] !== 'text') {
            $this->json(['ok' => false], 422);
            return;
        }

        array_splice($blocks, $index, 1);
        $app->offerLayout->save($blocks);
        $this->json(['ok' => true]);
    }

    /** The rendered inline fragment of one block of the offer page, or null if it is not there. */
    private function renderBlock(?string $id, string $returnPath): ?string
    {
        if ($id === null) {
            return null;
        }
        $app = $this->app;
        $view = $app->offerLayout->view($app->translator->locale(), $app->locales->default(), true);
        foreach ($view as $block) {
            if ($block['id'] === $id) {
                return $app->view()->render('@admin/inline/_block.twig', [
                    'block' => $block,
                    'page_path' => '/admin/offer-page',
                    'partial' => 'offer/_block_' . $block['type'] . '.twig',
                    'fields' => $block['type'] === 'text' ? ['heading', 'body', 'button_label', 'button_url'] : [],
                    'label_key' => 'core.offer_page.type.' . $block['type'],
                    'deletable' => $block['type'] === 'text',
                    'add_types' => ['text' => 'core.offer_page.type.text'],
                    'settings_enabled' => false,
                    'return_path' => $returnPath,
                ]);
            }
        }

        return null;
    }

    /**
     * The stored blocks with the form's values: enabled, and the texts of the
     * language the administration is in. Other languages are kept as they are.
     *
     * @param list<array<string, mixed>> $stored
     * @return list<array<string, mixed>>
     */
    private function fromForm(array $stored): array
    {
        $posted = is_array($_POST['blocks'] ?? null) ? $_POST['blocks'] : [];
        $locale = $this->app->translator->locale();
        $blocks = [];

        foreach ($stored as $block) {
            $id = $block['id'];
            if (!isset($posted[$id]) || !is_array($posted[$id])) {
                $blocks[] = $block;
                continue;
            }
            $input = $posted[$id];
            $texts = $block['texts'];
            if ($block['type'] === 'text') {
                // A field the form does not have stays as it is stored.
                foreach (['heading', 'body', 'button_label', 'button_url'] as $field) {
                    if (is_string($input['texts'][$locale][$field] ?? null)) {
                        $texts[$locale][$field] = HomeLayout::clean('text', $field, $input['texts'][$locale][$field]);
                    }
                }
            }
            $blocks[] = ['id' => $id, 'type' => $block['type'], 'enabled' => isset($input['partial']) ? $block['enabled'] : isset($input['enabled']), 'texts' => $texts];
        }

        return $blocks;
    }

    /**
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
            // The core's own parts exist once; only text blocks are copied.
            return $blocks[$index]['type'] === 'text' ? HomeLayout::duplicateAfter($blocks, $id) : $blocks;
        }

        if ($direction === 'toggle') {
            $blocks[$index]['enabled'] = !$blocks[$index]['enabled'];

            return $blocks;
        }

        if ($direction === 'delete') {
            // The core's own parts can be hidden, not removed.
            if ($blocks[$index]['type'] === 'text') {
                array_splice($blocks, $index, 1);
            }
        } else {
            $target = $direction === 'up' ? $index - 1 : $index + 1;
            if ($target >= 0 && $target < count($blocks)) {
                [$blocks[$index], $blocks[$target]] = [$blocks[$target], $blocks[$index]];
            }
        }

        return $blocks;
    }

    /** A text field saved from the page itself, with JavaScript: the cleaned value comes back. */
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

        $app->offerLayout->save(HomeLayout::ordered($app->offerLayout->blocks(), $ids));
        $this->json(['ok' => true]);
    }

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

        $clean = $app->offerLayout->setField($data['block'], $locale, $data['field'], $data['value']);
        if ($clean === null) {
            $this->json(['ok' => false], 422);
            return;
        }
        $this->json(['ok' => true, 'value' => $clean]);
    }
}
