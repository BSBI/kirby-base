<?php

declare(strict_types=1);

/**
 * pagestats panel section (bsbi-web #1021).
 *
 * The page's own visitors and page views from Fathom: today, this month and
 * this year, for each language with its own content. The Panel fetches a
 * section's data only when its tab is shown, so Fathom is asked only when
 * someone opens the tab; figures are then kept for 30 minutes.
 *
 * Blueprint usage, as a tab on a page blueprint (or its shared layout):
 * <code>
 * tabs:
 *   stats: tabs/page-stats
 * </code>
 *
 * See documentation/fathom.md, "Figures for each page".
 */

use BSBI\WebBase\helpers\PageStatsPanel;
use Kirby\Cms\Page;

return [
    'computed' => [
        /**
         * The figures, or why there aren't any. `?refresh=1` asks Fathom again.
         *
         * @return array<string, mixed>
         */
        'stats' => function (): array {
            // Kirby binds section closures to the Section, which PHPStan can't see
            $model = $this->model(); // @phpstan-ignore variable.undefined
            if (!$model instanceof Page) {
                $message = PageStatsPanel::text('pagesOnly', 'Page figures are only shown on pages.');
                return ['state' => 'off', 'message' => $message, 'updated' => '', 'fathomUrl' => '', 'languages' => []];
            }
            return PageStatsPanel::forSite(kirby())->props($model, new DateTimeImmutable(), get('refresh') === '1');
        },
    ],
];
