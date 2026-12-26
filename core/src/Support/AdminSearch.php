<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Modulento\Core\App;
use Twig\Error\LoaderError;

/**
 * Administration -> the search box every admin layout shares (see
 * Controller\AdminSearchController, _tools.twig): a plain case-insensitive
 * substring match, nothing fancier - App::adminMenu() is a few dozen
 * entries, the handbook fourteen small static chapters, well within what a
 * LIKE-style scan handles instantly (Account\Accounts::list() does the same
 * for accounts, the house style for search in this project).
 */
final class AdminSearch
{
    /** How much of a handbook chapter's plain text surrounds the first match, shown as its own result line. */
    private const SNIPPET_RADIUS = 80;

    /**
     * @return array{
     *     functions: list<array{label: string, path: string, group: string}>,
     *     handbook: list<array{title: string, slug: string, snippet: string}>,
     *     more: list<array{label: string, results: list<array{label: string, path: string, hint?: string}>}>
     * }
     */
    public static function search(App $app, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['functions' => [], 'handbook' => [], 'more' => []];
        }

        return [
            'functions' => self::searchFunctions($app, $query),
            'handbook' => self::searchHandbook($app, $query),
            'more' => self::searchExtensions($app, $query),
        ];
    }

    /** What the search box says it finds: an extension's own wording where one is given. */
    public static function placeholder(App $app): string
    {
        $own = array_filter(array_column($app->adminSearches(), 'placeholder_key'));

        return $app->translator->trans(reset($own) ?: 'core.admin.search.placeholder');
    }

    /** @return list<array{label: string, results: list<array{label: string, path: string, hint?: string}>}> */
    private static function searchExtensions(App $app, string $query): array
    {
        $groups = [];
        foreach ($app->adminSearches() as $search) {
            try {
                $results = ($search['provider'])($query, $app);
            } catch (\Throwable $e) {
                error_log('Admin search, ' . $search['label_key'] . ': ' . $e->getMessage());
                continue;
            }
            if ($results !== []) {
                $groups[] = ['label' => $app->translator->trans($search['label_key']), 'results' => $results];
            }
        }

        return $groups;
    }

    /** @return list<array{label: string, path: string, group: string}> */
    private static function searchFunctions(App $app, string $query): array
    {
        $matches = [];
        foreach ($app->adminMenu() as $entry) {
            if (!$app->auth->can($entry['permission'])) {
                continue;
            }
            $label = $app->translator->trans($entry['label_key']);
            if (mb_stripos($label, $query) === false && mb_stripos($entry['path'], $query) === false) {
                continue;
            }
            $matches[] = ['label' => $label, 'path' => $entry['path'], 'group' => $entry['group']];
        }

        return $matches;
    }

    /** @return list<array{title: string, slug: string, snippet: string}> */
    private static function searchHandbook(App $app, string $query): array
    {
        $locale = $app->translator->locale();
        $matches = [];
        foreach (Handbook::CHAPTERS as $slug => $titleKey) {
            $title = $app->translator->trans($titleKey);
            $text = self::chapterText($app, $locale, $slug);

            $titleHit = mb_stripos($title, $query) !== false;
            $textPos = mb_stripos($text, $query);
            if (!$titleHit && $textPos === false) {
                continue;
            }

            $matches[] = ['title' => $title, 'slug' => $slug, 'snippet' => $textPos !== false ? self::snippet($text, $textPos, mb_strlen($query)) : ''];
        }

        return $matches;
    }

    /** The chapter's rendered prose, stripped to plain text - same locale-with-English-fallback as HandbookController::chapter(). */
    private static function chapterText(App $app, string $locale, string $slug): string
    {
        try {
            $html = $app->view()->render('handbook/' . $locale . '/' . $slug . '.twig');
        } catch (LoaderError) {
            $html = $app->view()->render('handbook/en/' . $slug . '.twig');
        }

        return trim(preg_replace('/\s+/', ' ', strip_tags($html)) ?? '');
    }

    private static function snippet(string $text, int $matchPos, int $matchLength): string
    {
        $start = max(0, $matchPos - self::SNIPPET_RADIUS);
        $length = self::SNIPPET_RADIUS * 2 + $matchLength;
        $snippet = mb_substr($text, $start, $length);

        return ($start > 0 ? '… ' : '') . $snippet . ($start + $length < mb_strlen($text) ? ' …' : '');
    }
}
