<?php

declare(strict_types=1);

namespace Modulento\Core\Install;

use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Content\Pages;
use RuntimeException;

/** Templates for the legal notice and the privacy policy of a new website: drafts, so nobody sees them before they are filled in. */
final class LegalPages
{
    public static function create(Pages $pages, string $root, string $locale, string $name, string $email): void
    {
        $dir = $root . '/core/install/legal/';
        $texts = require $dir . (is_file($dir . $locale . '.php') ? $locale : 'en') . '.php';
        $values = ['{name}' => htmlspecialchars($name), '{email}' => htmlspecialchars($email)];

        foreach ($texts as $role => $text) {
            $saved = $pages->save(null, [
                'status' => 'draft', 'role' => $role, 'in_header' => false, 'in_footer' => false,
                'in_home' => false, 'teaser_image' => null, 'position' => 0, 'parent_id' => null,
            ], [$locale => ['title' => $text['title'], 'slug' => $text['slug'], 'meta_description' => '', 'teaser' => '']]);
            if ($saved['errors'] !== []) {
                throw new RuntimeException('Legal page "' . $role . '": ' . $saved['errors'][0]['key']);
            }
            $pages->saveBlocks((int) $saved['id'], [[
                'id' => 'legal-' . $role, 'type' => 'text', 'enabled' => true, 'settings' => [],
                'texts' => [$locale => ['body' => HomeLayout::clean('text', 'body', strtr($text['body'], $values))]],
            ]]);
        }
    }
}
