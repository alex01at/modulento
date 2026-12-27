<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Content\HomeLayout;
use Modulento\Core\Media\Library;

/** The form with every block of the home page. What it sends goes to LayoutController::save(). */
final class AdminHomeController extends Controller
{
    public function index(array $params): void
    {
        $app = $this->app;
        $extra = $app->pageBlockTypes();
        $labels = HomeLayout::typeLabels($extra);

        $this->render('@admin/home_edit.twig', [
            'locale' => $app->translator->locale(),
            'default_locale' => $app->locales->default(),
            'blocks' => array_map(
                fn (array $block) => $block + ['label_key' => $labels[$block['type']] ?? ('core.home.type.' . $block['type'])],
                $app->drafts->document('home')['blocks'] ?? []
            ),
            'types' => $app->addableBlockTypes(),
            'fields' => HomeLayout::textFields($extra),
            'pictures' => array_map(fn (array $row) => ['url' => Library::url($row['file']), 'title' => $row['title']],
                $app->media->list(1, 200)['rows']),
            'customized' => $app->homeLayout->isCustomized(),
        ]);
    }
}
