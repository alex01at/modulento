<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

use Modulento\Core\Support\AdminSearch;

/**
 * Administration -> the search box in the top bar of either admin layout
 * (_tools.twig, shared by layout_header.twig and layout_sidebar.twig):
 * finds admin menu entries ("functions"), handbook chapters and whatever an
 * extension adds through Registrar::adminSearch().
 */
final class AdminSearchController extends Controller
{
    public function index(array $params): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $results = AdminSearch::search($this->app, $query);

        $this->render('@admin/search.twig', [
            'query' => $query,
            'functions' => $results['functions'],
            'handbook' => $results['handbook'],
            'more' => $results['more'],
        ]);
    }
}
