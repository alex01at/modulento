<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Content\BlockSettings;
use Modulento\Core\Content\DraftException;
use Modulento\Core\Content\Drafts;
use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Support\Router;
use Modulento\Core\Support\Session;

/**
 * Everything that changes the blocks of the home page or of a content page:
 * the forms (which work without scripts) and the requests of the in-place
 * editor. All of it goes into the page's draft (Content\Drafts); visitors see
 * it once that is published. The kinds of page differ only in their address
 * (App::layoutScope()): the home page, a content page, a page of an extension.
 */
final class LayoutController extends Controller
{
    /** Settings that run through many values while they are chosen. */
    private const SLIDING = ['background_color', 'background_color2', 'background_opacity', 'text_color', 'shape_color', 'shape_opacity', 'count',
        'background_position', 'overlay_color', 'overlay_opacity', 'shadow_color', 'shadow_x', 'shadow_y', 'shadow_blur', 'shadow_opacity', 'radius', 'anchor'];

    /** The addresses one page is edited through, below $base. */
    public static function routes(Router $router, string $base, string $permission): void
    {
        $router->post($base, [self::class, 'save'], $permission);
        foreach (['field', 'order', 'add', 'delete', 'settings', 'draft'] as $request) {
            $router->post($base . '/' . $request, [self::class, $request], $permission);
        }
        $router->get($base . '/design/{name}', [self::class, 'stylesheet'], $permission);
    }

    /**
     * A form: the fields it has are put on the blocks, then its button's step is
     * done (add, insert, move, hide, copy, remove, publish, undo, ...). Answers
     * with a redirect, or with JSON to a request that asks for it.
     */
    public function save(array $params): void
    {
        $scope = $this->scope($params);
        $document = $this->app->drafts->document($scope);
        $back = $this->safeReturn($this->defaultReturn($scope));
        if ($document === null) {
            $this->redirect(Drafts::pageId($scope) === null ? '/admin' : '/admin/pages');
            return;
        }

        $action = (string) ($_POST['action'] ?? 'save');
        $version = is_numeric($_POST['version'] ?? null) ? (int) $_POST['version'] : null;
        $message = ['success', 'core.draft.saved', []];

        try {
            if ($action === 'reset' && $scope === 'home') {
                $this->app->homeLayout->reset();
                $this->app->drafts->discard($scope);
                $message = ['success', 'core.home.reset_done', []];
            } elseif ($action === 'discard') {
                $this->app->drafts->discard($scope);
                $message = ['success', 'core.draft.discarded', []];
            } elseif ($action === 'undo' || $action === 'redo') {
                $this->app->drafts->move($scope, $action === 'undo' ? -1 : 1, $version, $this->accountId());
                $message = ['success', $action === 'undo' ? 'core.draft.undone' : 'core.draft.redone', []];
            } else {
                $before = $document['blocks'] = BlockSettings::uniqueAnchors($this->fromForm($document['blocks']));
                $document['blocks'] = $this->step($document['blocks'], $action, $message);
                if (count($document['blocks']) > max(HomeLayout::MAX_BLOCKS, count($before))) {
                    $message = ['error', 'core.home.limit', ['max' => (string) HomeLayout::MAX_BLOCKS]];
                } else {
                    $this->app->drafts->write($scope, $document, $version, '', $this->accountId());
                }
                if ($action === 'publish') {
                    $wasDraft = $this->app->drafts->state($scope)['page_draft'];
                    $this->app->drafts->publish($scope, null, !empty($_POST['force']));
                    $message = ['success', $wasDraft ? 'core.draft.page_published' : 'core.draft.published', []];
                }
            }
        } catch (DraftException $e) {
            $message = ['error', $e->getMessage(), []];
        }

        [$kind, $key, $replacements] = $message;
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            $kind === 'success'
                ? $this->answer($scope, ['message' => $this->trans($key, $replacements)])
                : $this->refuse($key, $key === DraftException::OUTDATED ? 409 : 422, $replacements);
            return;
        }
        Session::flash($kind, $this->trans($key, $replacements));
        $this->redirect($back);
    }

    /** Publish, discard, undo and redo from the bar, with JavaScript. */
    public function draft(array $params): void
    {
        $data = $this->input();
        $this->attempt($params, function (string $scope) use ($data): void {
            $drafts = $this->app->drafts;
            $wasDraft = $drafts->state($scope)['page_draft'];
            match ($data['action'] ?? null) {
                'publish' => $drafts->publish($scope, $this->version($data), !empty($data['force'])),
                'discard' => $drafts->discard($scope),
                'undo' => $drafts->move($scope, -1, $this->version($data), $this->accountId()),
                'redo' => $drafts->move($scope, 1, $this->version($data), $this->accountId()),
                default => throw new DraftException('core.inline.failed'),
            };
            $done = ['publish' => $wasDraft ? 'page_published' : 'published', 'discard' => 'discarded', 'undo' => 'undone', 'redo' => 'redone'][$data['action']];
            $this->answer($scope, ['message' => $this->trans('core.draft.' . $done)]);
        });
    }

    /** The order of the blocks as dragged on the page, and the widths that changed with it. */
    public function order(array $params): void
    {
        $data = $this->input();
        $ids = is_array($data['order'] ?? null) ? $data['order'] : null;
        if ($ids === null || array_filter($ids, fn ($id) => !is_string($id) || preg_match('/^[a-z0-9-]{1,32}$/', $id) !== 1) !== []) {
            $this->refuse();
            return;
        }
        $this->attempt($params, function (string $scope, array $document) use ($data, $ids): void {
            $document['blocks'] = BlockSettings::withWidths(HomeLayout::ordered($document['blocks'], $ids), $data['widths'] ?? null);
            $this->store($scope, $document, $data);
            $this->answer($scope);
        });
    }

    /** A block added or inserted: its rendered fragment comes back. */
    public function add(array $params): void
    {
        $data = $this->input();
        $after = is_string($data['after'] ?? null) ? $data['after'] : '';
        $choice = is_string($data['add_type'] ?? null) ? $data['add_type'] : '';
        if (!preg_match('/^(start|end|[a-z0-9-]{1,32})$/', $after)) {
            $this->refuse();
            return;
        }
        $this->attempt($params, function (string $scope, array $document) use ($data, $after, $choice): void {
            $blocks = $document['blocks'];
            $before = array_column($blocks, 'id');
            $blocks = $this->insert($blocks, $after, $choice);
            $new = array_values(array_diff(array_column($blocks, 'id'), $before))[0] ?? null;
            if ($new === null) {
                $this->refuse();
                return;
            }
            if (count($blocks) > HomeLayout::MAX_BLOCKS) {
                $this->refuse('core.home.limit', 422, ['max' => (string) HomeLayout::MAX_BLOCKS]);
                return;
            }
            // Inserted beside another block, the page says how the row is divided from now on.
            if (is_string($data['width'] ?? null)) {
                $blocks = BlockSettings::withWidths($blocks, [$new => $data['width']]);
            }
            $document['blocks'] = BlockSettings::withWidths($blocks, $data['widths'] ?? null);
            $this->store($scope, $document, $data);
            $this->answer($scope, ['id' => $new, 'html' => $this->renderBlock($scope, $new, $this->safePath($data['return'] ?? null, $this->defaultReturn($scope)))]);
        });
    }

    public function delete(array $params): void
    {
        $data = $this->input();
        $this->attempt($params, function (string $scope, array $document) use ($data): void {
            $index = $this->indexOf($document['blocks'], $data['block'] ?? null);
            if ($index === null) {
                $this->refuse();
                return;
            }
            array_splice($document['blocks'], $index, 1);
            $this->store($scope, $document, $data);
            $this->answer($scope);
        });
    }

    /** A block's settings from the side panel: the cleaned values come back. */
    public function settings(array $params): void
    {
        $data = $this->input();
        $this->attempt($params, function (string $scope, array $document) use ($data): void {
            $index = $this->indexOf($document['blocks'], $data['block'] ?? null);
            if ($index === null) {
                $this->refuse();
                return;
            }
            $settings = BlockSettings::clean($document['blocks'][$index]['type'], is_array($data['settings'] ?? null) ? $data['settings'] : []);
            $before = $document['blocks'][$index]['settings'];
            $document['blocks'][$index]['settings'] = $settings;
            $document['blocks'] = BlockSettings::uniqueAnchors($document['blocks'], $data['block']);
            $settings = $document['blocks'][$index]['settings'];
            $changed = array_values(array_filter(array_keys($settings + $before), fn (string $name): bool => ($settings[$name] ?? null) !== ($before[$name] ?? null)));
            // Dragging through colours or numbers sends many values: together they are one step to
            // undo. Anything chosen (a picture, a width) is a step of its own.
            $sliding = count($changed) === 1 && in_array($changed[0], self::SLIDING, true);
            $this->store($scope, $document, $data, $sliding ? 'settings:' . $data['block'] . ':' . $changed[0] : '');
            $this->answer($scope, ['settings' => $settings]);
        });
    }

    /** A text changed on the page itself: the cleaned value comes back. */
    public function field(array $params): void
    {
        $data = $this->input();
        $locale = is_string($data['locale'] ?? null) ? $data['locale'] : '';
        if (!$this->app->locales->isEnabled($locale) || !is_string($data['field'] ?? null) || !is_string($data['value'] ?? null)) {
            $this->refuse();
            return;
        }
        $this->attempt($params, function (string $scope, array $document) use ($data, $locale): void {
            $index = $this->indexOf($document['blocks'], $data['block'] ?? null);
            $type = $index === null ? '' : $document['blocks'][$index]['type'];
            if ($index === null || !in_array($data['field'], HomeLayout::textFields($this->app->pageBlockTypes())[$type] ?? [], true)) {
                $this->refuse();
                return;
            }
            $value = HomeLayout::clean($type, $data['field'], $data['value'], $this->app->pageBlockTypes());
            $document['blocks'][$index]['texts'][$locale][$data['field']] = $value;
            $this->store($scope, $document, $data);
            $this->answer($scope, ['value' => $value]);
        });
    }

    /** The title of a content page, changed on the page itself. */
    public function title(array $params): void
    {
        $data = $this->input();
        $locale = is_string($data['locale'] ?? null) ? $data['locale'] : '';
        $value = ($data['field'] ?? null) === 'title' && is_string($data['value'] ?? null) && $this->app->locales->isEnabled($locale)
            ? $this->app->pages->cleanTitle((int) $params['id'], $locale, $data['value']) : null;
        if ($value === null) {
            $this->refuse();
            return;
        }
        $this->attempt($params, function (string $scope, array $document) use ($data, $locale, $value): void {
            $document['titles'][$locale] = $value;
            $this->store($scope, $document, $data);
            $this->answer($scope, ['value' => $value]);
        });
    }

    /** The design stylesheet with the draft's blocks - never public, unlike the published one. */
    public function stylesheet(array $params): void
    {
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: no-store');
        echo $this->app->draftCss($this->scope($params));
    }

    private function scope(array $params): string
    {
        if (isset($params['id'])) {
            return 'page:' . (int) $params['id'];
        }

        // Never a page by default: a change must not end up in another page's draft.
        return $this->app->layoutScope($this->app->path) ?? throw new \LogicException('No page is edited at ' . $this->app->path);
    }

    private function defaultReturn(string $scope): string
    {
        if (isset($this->app->blockPages()[$scope])) {
            return $this->app->blockPages()[$scope]['path'] . '?edit=1';
        }
        $id = Drafts::pageId($scope);

        return $id === null ? '/admin/home' : '/admin/pages/' . $id;
    }

    private function accountId(): ?int
    {
        $account = $this->app->auth->account();

        return $account === null ? null : (int) $account['id'];
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        $data = json_decode((string) file_get_contents('php://input'), true);

        return is_array($data) ? $data : [];
    }

    private function version(array $data): ?int
    {
        return is_numeric($data['version'] ?? null) ? (int) $data['version'] : null;
    }

    /** @param \Closure(string, array): void $do */
    private function attempt(array $params, \Closure $do): void
    {
        $scope = $this->scope($params);
        $document = $this->app->drafts->document($scope);
        if ($document === null) {
            $this->refuse('core.error.not_found', 404);
            return;
        }
        try {
            $do($scope, $document);
        } catch (DraftException $e) {
            $this->refuse($e->getMessage(), in_array($e->getMessage(), [DraftException::OUTDATED, DraftException::LIVE_CHANGED], true) ? 409 : 422);
        }
    }

    private function store(string $scope, array $document, array $data, string $tag = ''): void
    {
        $this->app->drafts->write($scope, $document, $this->version($data), $tag, $this->accountId());
    }

    private function answer(string $scope, array $more = []): void
    {
        $this->json(['ok' => true, 'draft' => $this->app->drafts->state($scope), 'design_url' => $this->app->draftDesignUrl($scope)] + $more);
    }

    private function refuse(string $key = 'core.inline.failed', int $status = 422, array $replacements = []): void
    {
        $this->json(['ok' => false, 'code' => $key, 'error' => $this->trans($key, $replacements)], $status);
    }

    /** @param list<array<string, mixed>> $blocks */
    private function indexOf(array $blocks, mixed $id): ?int
    {
        $index = is_string($id) ? array_search($id, array_column($blocks, 'id'), true) : false;

        return $index === false ? null : (int) $index;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @return list<array<string, mixed>> unchanged when there is no such type or widget
     */
    private function insert(array $blocks, string $after, string $choice): array
    {
        if (str_starts_with($choice, 'widget:')) {
            $widget = $this->app->widgets->block(substr($choice, 7));

            return $widget === null ? $blocks : HomeLayout::placeAfter($blocks, $after, $widget);
        }

        return in_array($choice, HomeLayout::types($this->app->pageBlockTypes()), true)
            ? HomeLayout::insertAfter($blocks, $after, $choice, BlockSettings::widthAfter($blocks, $after))
            : $blocks;
    }

    /**
     * What the button of a form asks for beyond saving its fields.
     *
     * @param list<array<string, mixed>> $blocks
     * @param array{0: string, 1: string, 2: array<string, string>} $message
     * @return list<array<string, mixed>>
     */
    private function step(array $blocks, string $action, array &$message): array
    {
        if ($action === 'add') {
            return $this->insert($blocks, 'end', (string) ($_POST['add_type'] ?? ''));
        }
        if (preg_match('/^insert:([a-z0-9-]{1,32})$/', $action, $match) === 1) {
            return $this->insert($blocks, $match[1], (string) ($_POST['add_type'] ?? ''));
        }
        if (preg_match('/^removewidget:([a-z0-9]{1,16})$/', $action, $match) === 1) {
            $this->app->widgets->removeOwn($match[1]);
            $message = ['success', 'core.widget.removed', []];

            return $blocks;
        }
        if (preg_match('/^(up|down|delete|toggle|duplicate|savewidget):([a-z0-9-]{1,32})$/', $action, $match) !== 1) {
            return $blocks;
        }
        $index = $this->indexOf($blocks, $match[2]);
        if ($index === null) {
            return $blocks;
        }

        switch ($match[1]) {
            case 'savewidget':
                $saved = $this->app->widgets->saveOwn((string) ($_POST['widget_name'] ?? ''), $blocks[$index]);
                $message = [$saved ? 'success' : 'error', $saved ? 'core.widget.saved' : 'core.widget.invalid_name', []];
                break;
            case 'duplicate':
                return HomeLayout::duplicateAfter($blocks, $match[2]);
            case 'toggle':
                $blocks[$index]['enabled'] = !$blocks[$index]['enabled'];
                break;
            case 'delete':
                array_splice($blocks, $index, 1);
                break;
            default:
                $target = $match[1] === 'up' ? $index - 1 : $index + 1;
                if (isset($blocks[$target])) {
                    [$blocks[$index], $blocks[$target]] = [$blocks[$target], $blocks[$index]];
                }
        }

        return $blocks;
    }

    /**
     * The blocks with the values of the form on them. A block that the form
     * does not know (added elsewhere meanwhile) is kept as it is.
     *
     * @param list<array<string, mixed>> $stored
     * @return list<array<string, mixed>>
     */
    private function fromForm(array $stored): array
    {
        $posted = is_array($_POST['blocks'] ?? null) ? $_POST['blocks'] : [];
        $extra = $this->app->pageBlockTypes();
        $fields = HomeLayout::textFields($extra);
        // Only the language the page is in is edited; the texts of the others stay.
        $locale = $this->app->translator->locale();

        return array_map(function (array $block) use ($posted, $extra, $fields, $locale): array {
            $input = $posted[$block['id']] ?? null;
            if (!is_array($input)) {
                return $block;
            }
            // A form on the page itself holds only a part of the block (its texts, or its
            // settings) and says so: what it does not send stays as it is stored. In the
            // full form a missing field means "empty" or "off".
            $partial = isset($input['partial']);
            foreach ($fields[$block['type']] as $field) {
                $value = $input['texts'][$locale][$field] ?? null;
                if (!$partial || is_string($value)) {
                    $block['texts'][$locale][$field] = HomeLayout::clean($block['type'], $field, is_string($value) ? $value : '', $extra);
                }
            }
            if (!$partial || isset($input['settings'])) {
                $block['settings'] = BlockSettings::clean($block['type'], (array) ($input['settings'] ?? []));
            }
            if (!$partial) {
                $block['enabled'] = isset($input['enabled']);
            }

            return $block;
        }, $stored);
    }

    /** The rendered inline fragment of one block, with the tools around it. */
    private function renderBlock(string $scope, string $id, string $returnPath): ?string
    {
        $app = $this->app;
        $app->draftScope = $scope;
        $extra = $app->pageBlockTypes();
        foreach ($app->draftView($scope, true) as $block) {
            if ($block['id'] === $id) {
                return $app->view()->render('@admin/inline/_block.twig', [
                    'block' => $block,
                    'page_path' => $app->layoutBase($scope),
                    'partial' => $block['template'],
                    'fields' => HomeLayout::textFields($extra)[$block['type']] ?? [],
                    'label_key' => $block['label_key'],
                    'deletable' => true,
                    'add_types' => $app->addableBlockTypes(),
                    'permission' => $app->layoutPermission($scope),
                    'return_path' => $returnPath,
                ]);
            }
        }

        return null;
    }
}
