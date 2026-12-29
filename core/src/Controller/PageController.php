<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Content\Pages;
use Modulento\Core\Support\Session;

final class PageController extends Controller
{
    /** Registered last of all routes: any one-segment address nothing else claimed. */
    public function show(array $params): void
    {
        $locale = $this->app->translator->locale();
        // Whoever may edit pages also reaches one that is still a draft - to write it.
        $editor = $this->app->auth->can('core.pages.manage') && $this->app->auth->impersonator() === null;
        $found = $this->app->pages->findBySlug($locale, $params['slug'], $editor);

        if ($found === null) {
            http_response_code(404);
            $this->render('error.twig', ['status' => 404, 'message_key' => 'core.error.not_found']);
            return;
        }

        if ($found['page']['status'] !== 'published' && !headers_sent()) {
            header('Cache-Control: no-store');
        }

        // Where this page lives in the other languages, for the language
        // menu and hreflang: its own slug there, or this text's slug where
        // a language has none.
        foreach ($this->app->locales->enabled() as $other) {
            $text = $found['page']['translations'][$other] ?? $found['text'];
            $this->app->alternatePaths[$other] = '/' . $text['slug'];
        }

        // While the page is edited (or previewed) its title may be one that is not published yet.
        $scope = $this->app->useDraft('page:' . $found['page']['id'], 'core.pages.manage');
        $draftTitle = $scope === null ? null : ($this->app->drafts->document($scope)['titles'][$found['text_locale']] ?? null);

        $this->render('page.twig', [
            'page' => [
                'id' => $found['page']['id'],
                'title' => $draftTitle ?? $found['text']['title'],
                'meta_description' => $found['text']['meta_description'],
                'locale' => $found['text_locale'],
                'role' => $found['page']['role'],
            ],
        ]);
    }

    public function index(array $params): void
    {
        $this->render('@admin/pages.twig', [
            'pages' => $this->app->pages->tree(),
            'default_locale' => $this->app->locales->default(),
        ]);
    }

    public function edit(array $params): void
    {
        $page = isset($params['id']) ? $this->app->pages->find((int) $params['id']) : null;
        if (isset($params['id']) && $page === null) {
            $this->redirect('/admin/pages');
            return;
        }

        $this->renderForm($page, []);
    }

    public function save(array $params): void
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $role = (string) ($_POST['role'] ?? '');

        $parentId = (int) ($_POST['parent_id'] ?? 0);

        $fields = [
            'status' => (string) ($_POST['status'] ?? 'draft'),
            'role' => in_array($role, Pages::ROLES, true) ? $role : null,
            'parent_id' => $parentId > 0 ? $parentId : null,
            'in_header' => isset($_POST['in_header']),
            'in_footer' => isset($_POST['in_footer']),
            'in_home' => isset($_POST['in_home']),
            'teaser_image' => HomeLayout::cleanMedia((string) ($_POST['teaser_image'] ?? '')) ?: null,
            'position' => (int) ($_POST['position'] ?? 0),
        ];

        // Only the language the form is in is actually edited (see page_edit.twig);
        // every other enabled language keeps its existing text untouched, instead
        // of being wiped because the form never carried its fields at all.
        $existing = $id !== null ? $this->app->pages->find($id) : null;
        $currentLocale = $this->app->translator->locale();

        $translations = [];
        foreach ($this->app->locales->enabled() as $locale) {
            if ($locale === $currentLocale) {
                $input = is_array($_POST['text'][$locale] ?? null) ? $_POST['text'][$locale] : [];
                $translations[$locale] = [
                    'title' => (string) ($input['title'] ?? ''),
                    'slug' => (string) ($input['slug'] ?? ''),
                    'meta_description' => (string) ($input['meta_description'] ?? ''),
                    'teaser' => (string) ($input['teaser'] ?? ''),
                ];
                continue;
            }
            $existingText = $existing['translations'][$locale] ?? null;
            if ($existingText !== null) {
                $translations[$locale] = [
                    'title' => $existingText['title'],
                    'slug' => $existingText['slug'],
                    'meta_description' => (string) ($existingText['meta_description'] ?? ''),
                    'teaser' => (string) ($existingText['teaser'] ?? ''),
                ];
            }
        }

        $result = $this->app->pages->save($id, $fields, $translations);

        if ($result['errors'] !== []) {
            // Show the form again with what was typed, not what is stored.
            $this->renderForm(
                ['id' => $id] + $fields + ['translations' => $translations],
                array_map(fn (array $error) => $this->trans($error['key'], $error['params']), $result['errors'])
            );
            return;
        }

        // Going public with changes still waiting in the editor would show the page without
        // them - empty, for a new one. A title typed into the form just now wins.
        if ($existing !== null && $existing['status'] !== 'published' && $fields['status'] === 'published') {
            $this->app->drafts->publish('page:' . $id, null, true);
            $title = $translations[$currentLocale]['title'] ?? '';
            if (trim($title) !== ($existing['translations'][$currentLocale]['title'] ?? null)) {
                $this->app->pages->setText((int) $id, $currentLocale, 'title', $title);
            }
        }

        // A new page defaults to "draft" on the form (no option is marked as
        // chosen), which is easy to save without noticing - say which one it is.
        Session::flash('success', $this->trans($fields['status'] === 'published' ? 'core.admin.pages.saved_published' : 'core.admin.pages.saved_draft'));
        // A new page has no content yet: on to where it is written.
        $slug = $id === null ? ($this->app->pages->find((int) $result['id'])['translations'][$currentLocale]['slug'] ?? null) : null;
        $this->redirect($slug !== null ? '/' . $slug . '?edit=1' : '/admin/pages/' . $result['id']);
    }

    public function delete(array $params): void
    {
        $this->app->pages->delete((int) $params['id']);
        $this->app->drafts->discard('page:' . (int) $params['id']);
        Session::flash('success', $this->trans('core.admin.pages.deleted'));
        $this->redirect('/admin/pages');
    }

    private function renderForm(?array $page, array $errors): void
    {
        $excludedId = $page['id'] ?? null;
        $excluded = $excludedId !== null ? [$excludedId, ...$this->app->pages->descendantIds((int) $excludedId)] : [];

        // Flattened in tree order (not plain position/id order), so siblings and their
        // children stay visually together in the "parent" dropdown's indentation.
        $flatten = function (array $nodes) use (&$flatten, $excluded): array {
            $out = [];
            foreach ($nodes as $node) {
                if (!in_array($node['id'], $excluded, true)) {
                    $out[] = $node;
                    $out = [...$out, ...$flatten($node['children'])];
                }
            }

            return $out;
        };

        $this->render('@admin/page_edit.twig', [
            'page' => $page,
            'errors' => $errors,
            'locales' => $this->app->locales->enabled(),
            'default_locale' => $this->app->locales->default(),
            'roles' => Pages::ROLES,
            'parent_options' => array_map(
                fn (array $candidate) => $candidate + ['indent' => str_repeat('— ', $this->app->pages->depth((int) $candidate['id']))],
                $flatten($this->app->pages->tree())
            ),
        ]);
    }
}
