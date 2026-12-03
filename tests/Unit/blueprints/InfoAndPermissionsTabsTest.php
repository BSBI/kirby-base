<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\blueprints;

use Kirby\Cms\App;
use Kirby\Cms\Page;
use PHPUnit\Framework\TestCase;

/**
 * The Info and Permissions tabs, alone and combined with a page's Stats and AI
 * access (bsbi-web #1021). A site with many tabs can use the combined tabs, so
 * Stats and AI access don't push its own tabs into the Panel's "…" menu; the
 * page's existing fields must be the same either way.
 */
final class InfoAndPermissionsTabsTest extends TestCase
{
    private static App $kirby;

    private const array INFO_FIELDS = [
        'publishedDate', 'publishedBy', 'updatedDate', 'updatedBy', 'reviewDate', 'reviewBy', 'lastTagSync',
    ];
    private const array PERMISSIONS_FIELDS = ['requiredRoles', 'requiredRolesUntil', 'password'];
    private const array AI_FIELDS = ['aiAccessInfo', 'aiAnswering', 'aiTraining'];

    public static function setUpBeforeClass(): void
    {
        // Every kirby-base blueprint, by name, as blueprints.php registers them
        $root = dirname(__DIR__, 3) . '/blueprints';
        $blueprints = [];
        foreach (['tabs', 'sections', 'fields'] as $folder) {
            foreach (glob("$root/$folder/*.yml") ?: [] as $file) {
                $blueprints[$folder . '/' . basename($file, '.yml')] = $file;
            }
        }
        $blueprints['pages/combined'] = [
            'tabs' => ['info' => 'tabs/info-and-stats', 'permissions' => 'tabs/permissions-and-ai-access'],
        ];
        $blueprints['pages/separate'] = [
            'tabs' => [
                'info' => 'tabs/info',
                'permissions' => 'tabs/permissions',
                'aiAccess' => 'tabs/ai-access',
                'stats' => 'tabs/page-stats',
            ],
        ];

        $dir = sys_get_temp_dir() . '/kirby-base-info-permissions-tabs';
        self::$kirby = new App([
            'roots'      => ['index' => $dir, 'content' => $dir . '/content', 'cache' => $dir . '/cache'],
            'blueprints' => $blueprints,
            'sections'   => ['pagestats' => require dirname(__DIR__, 3) . '/sections/pagestats.php'],
        ]);
    }

    /**
     * @return array<string, array<string, mixed>> the page's tabs, by name
     */
    private static function tabs(Page $page): array
    {
        return array_column($page->blueprint()->tabs(), null, 'name');
    }

    private static function page(string $template): Page
    {
        App::instance(self::$kirby);
        return new Page(['slug' => $template, 'template' => $template, 'kirby' => self::$kirby]);
    }

    public function testTheCombinedTabsKeepEveryFieldAndAddAiAccessAndStats(): void
    {
        $blueprint = self::page('combined')->blueprint();

        self::assertSame(['info', 'permissions'], array_keys(self::tabs(self::page('combined'))));
        $fields = array_keys($blueprint->fields());
        foreach ([...self::INFO_FIELDS, ...self::PERMISSIONS_FIELDS, ...self::AI_FIELDS] as $field) {
            self::assertContains(strtolower($field), array_map('strtolower', $fields), "$field is on the page");
        }
        self::assertSame('pagestats', $blueprint->section('pageStats')?->type());
    }

    public function testEachCombinedTabIsTwoColumnsSideBySide(): void
    {
        $tabs = self::tabs(self::page('combined'));

        foreach (['info', 'permissions'] as $tab) {
            $columns = array_values($tabs[$tab]['columns']);
            self::assertCount(2, $columns, "$tab has two columns");
            self::assertSame(['1/2', '1/2'], array_column($columns, 'width'));
        }
        self::assertSame('Info', $tabs['info']['label']);
        self::assertSame('Permissions', $tabs['permissions']['label']);
    }

    public function testAPagesAiChoicesAreAllowedOrNotAllowed(): void
    {
        // "To decide" is for a site's config; on a page it was a third way of
        // saying "not allowed". "Blocked" would overstate a robots.txt request.
        $section = \Kirby\Data\Yaml::read(dirname(__DIR__, 3) . '/blueprints/sections/ai-access.yml');

        foreach (['aiAnswering', 'aiTraining'] as $field) {
            self::assertSame(
                ['inherit' => 'Same as the page above (or the site default)', 'open' => 'Allowed', 'closed' => 'Not allowed'],
                $section['fields'][$field]['options']
            );
        }
        self::assertStringContainsString("can't stop one that doesn't", $section['fields']['aiAccessInfo']['text']);
    }

    public function testTheSeparateTabsStillHaveTheirFields(): void
    {
        $blueprint = self::page('separate')->blueprint();

        self::assertSame(['info', 'permissions', 'aiAccess', 'stats'], array_keys(self::tabs(self::page('separate'))));
        $fields = array_map('strtolower', array_keys($blueprint->fields()));
        foreach ([...self::INFO_FIELDS, ...self::PERMISSIONS_FIELDS, ...self::AI_FIELDS] as $field) {
            self::assertContains(strtolower($field), $fields, "$field is on the page");
        }
        self::assertSame('pagestats', $blueprint->section('pageStats')?->type());
    }
}
