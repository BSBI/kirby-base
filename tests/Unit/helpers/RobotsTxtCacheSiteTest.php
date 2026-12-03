<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\KirbyInternalHelper;
use Kirby\Cms\App;
use Kirby\Filesystem\Dir;
use PHPUnit\Framework\TestCase;

/**
 * robots.txt on a real site: built once and kept, and rebuilt after a page
 * changes, through the plugin's page.*:after hook.
 */
final class RobotsTxtCacheSiteTest extends TestCase
{
    private static string $root;

    // Booted once: Kirby registers global handlers, which PHPUnit flags as risky inside a test.
    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/kb-robots-cache-' . uniqid();
        Dir::make(self::$root . '/content/public');
        file_put_contents(self::$root . '/content/public/default.txt', 'Title: Public');
        $hooks = require dirname(__DIR__, 3) . '/hooks.php';
        new App([
            'roots' => [
                'index'   => self::$root,
                'content' => self::$root . '/content',
                'site'    => self::$root . '/site',
                'logs'    => self::$root . '/site/logs',
                'cache'   => self::$root . '/cache',
            ],
            'options' => [
                // The plugin isn't registered here, so Kirby reads the plain cache key.
                'cache.open-foundations.kirby-base.robots' => ['type' => 'memory'],
            ],
            'hooks' => [
                'page.*:after' => $hooks['page.*:after'],
                'site.*:after' => $hooks['site.*:after'],
            ],
        ]);
        App::instance()->impersonate('kirby');
    }

    public static function tearDownAfterClass(): void
    {
        Dir::remove(self::$root);
    }

    private function robotsTxt(): string
    {
        return (new KirbyInternalHelper())->getRobotsTxt();
    }

    public function testTheBuiltFileIsKeptUntilAPageChanges(): void
    {
        $before = $this->robotsTxt();
        self::assertStringNotContainsString('Disallow: /public', $before);

        // A password closes the page to crawlers. Written straight to disk, the
        // change isn't seen: the kept copy is served.
        file_put_contents(self::$root . '/content/public/default.txt', "Title: Public\n\n----\n\nPassword: secret");
        App::instance()->site()->purge();
        self::assertSame($before, $this->robotsTxt());

        // Changed through Kirby, the hook drops the kept copy.
        App::instance()->page('public')?->update(['password' => 'secret']);
        self::assertStringContainsString('Disallow: /public', $this->robotsTxt());
    }
}
