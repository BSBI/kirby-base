<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\RobotsTxtCache;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use PHPUnit\Framework\TestCase;

/**
 * When the kept robots.txt is dropped. Kirby fires page.render:after on every
 * page view, so a page.*:after hook dropped it on every view and it was rebuilt
 * from the whole site each time (7–17s on bsbi.org). Only changes that can
 * alter robots.txt drop it.
 */
final class RobotsTxtCacheHooksTest extends TestCase
{
    private static App $kirby;

    public static function setUpBeforeClass(): void
    {
        $dir = sys_get_temp_dir() . '/kirby-base-robots-hooks-' . uniqid();
        mkdir($dir . '/content/1_about', 0777, true);
        file_put_contents($dir . '/content/1_about/default.txt', "Title: About\n");
        file_put_contents($dir . '/content/site.txt', "Title: Site\n");
        self::$kirby = new App([
            'roots'     => ['index' => $dir, 'content' => $dir . '/content', 'cache' => $dir . '/cache'],
            'options'   => ['cache.' . RobotsTxtCache::CACHE => ['type' => 'memory']],
            'hooks'     => RobotsTxtCache::hooks(),
            'templates' => ['default' => $dir . '/default.php'],
        ]);
        file_put_contents($dir . '/default.php', '<?= $page->title() ?>');
    }

    protected function setUp(): void
    {
        App::instance(self::$kirby);
        self::$kirby->impersonate('kirby');
        self::$kirby->cache(RobotsTxtCache::CACHE)->set('robots-default-x', 'kept', 60);
    }

    private static function kept(): bool
    {
        return self::$kirby->cache(RobotsTxtCache::CACHE)->get('robots-default-x') === 'kept';
    }

    private static function about(): Page
    {
        $page = self::$kirby->page('about');
        self::assertInstanceOf(Page::class, $page);
        return $page;
    }

    public function testShowingAPageKeepsIt(): void
    {
        self::about()->render();

        self::assertTrue(self::kept());
    }

    public function testAnOrdinaryEditKeepsIt(): void
    {
        self::about()->update(['title' => 'About us', 'text' => 'Hello']);

        self::assertTrue(self::kept());
    }

    public function testAPasswordRolesOrAiChoiceDropsIt(): void
    {
        foreach (['password' => 'secret', 'requiredRoles' => 'member', 'aiTraining' => 'open'] as $field => $value) {
            self::$kirby->cache(RobotsTxtCache::CACHE)->set('robots-default-x', 'kept', 60);
            self::about()->update([$field => $value]);
            self::assertFalse(self::kept(), "changing $field");
        }
    }

    public function testPublishingOrRenamingAPageDropsIt(): void
    {
        self::about()->changeStatus('unlisted');
        self::assertFalse(self::kept());

        self::$kirby->cache(RobotsTxtCache::CACHE)->set('robots-default-x', 'kept', 60);
        self::about()->changeSlug('about-us');
        self::assertFalse(self::kept());
    }
}
