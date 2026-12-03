<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\RobotsTxtCache;
use Kirby\Cache\MemoryCache;
use PHPUnit\Framework\TestCase;

/**
 * The built robots.txt is kept, so the whole site isn't read on every request.
 */
final class RobotsTxtCacheTest extends TestCase
{
    private int $builds = 0;

    private function build(string $text = "User-agent: *\nDisallow: /panel/\n"): \Closure
    {
        return function () use ($text): string {
            $this->builds++;
            return $text;
        };
    }

    public function testASecondRequestUsesTheKeptCopy(): void
    {
        $cache = new RobotsTxtCache(new MemoryCache(), 60);

        $first = $cache->get('', '', $this->build());
        $second = $cache->get('', '', $this->build('something else'));

        self::assertSame($first, $second);
        self::assertSame(1, $this->builds);
    }

    public function testEachLanguageAndSetOfAdditionalRulesIsKeptSeparately(): void
    {
        $cache = new RobotsTxtCache(new MemoryCache(), 60);

        self::assertSame('en', $cache->get('en', '', $this->build('en')));
        self::assertSame('cy', $cache->get('cy', '', $this->build('cy')));
        self::assertSame('extra', $cache->get('en', 'Disallow: /x/', $this->build('extra')));
        self::assertSame('en', $cache->get('en', '', $this->build('not used')));
        self::assertSame(3, $this->builds);
    }

    public function testAChangedConfigOrKirbyBaseVersionIsNotServedTheOldCopy(): void
    {
        // A deploy that changes the crawler config or kirby-base shows at once,
        // rather than when the kept copy expires (bsbi-web #1019)
        $store = new MemoryCache();

        $before = new RobotsTxtCache($store, 60, RobotsTxtCache::fingerprint(['protectedPaths' => ['/members/']], '3.81.2'));
        $newConfig = new RobotsTxtCache($store, 60, RobotsTxtCache::fingerprint(['protectedPaths' => ['/members/', '/x$']], '3.81.2'));
        $newVersion = new RobotsTxtCache($store, 60, RobotsTxtCache::fingerprint(['protectedPaths' => ['/members/']], '3.81.3'));
        $same = new RobotsTxtCache($store, 60, RobotsTxtCache::fingerprint(['protectedPaths' => ['/members/']], '3.81.2'));

        self::assertSame('old', $before->get('', '', $this->build('old')));
        self::assertSame('config', $newConfig->get('', '', $this->build('config')));
        self::assertSame('version', $newVersion->get('', '', $this->build('version')));
        self::assertSame('old', $same->get('', '', $this->build('not used')));
        self::assertSame(3, $this->builds);
    }

    public function testZeroMinutesBuildsItEveryTime(): void
    {
        $cache = new RobotsTxtCache(new MemoryCache(), 0);

        $cache->get('', '', $this->build());
        $cache->get('', '', $this->build());

        self::assertSame(2, $this->builds);
    }

    public function testAnEmptyBuildIsNotKept(): void
    {
        $cache = new RobotsTxtCache(new MemoryCache(), 60);

        $cache->get('', '', $this->build(''));
        $cache->get('', '', $this->build());

        self::assertSame(2, $this->builds);
    }

    public function testFlushingTheCacheRebuildsIt(): void
    {
        $store = new MemoryCache();
        $cache = new RobotsTxtCache($store, 60);
        $cache->get('', '', $this->build());

        $store->flush();
        $cache->get('', '', $this->build());

        self::assertSame(2, $this->builds);
    }

    public function testTheMinutesOption(): void
    {
        self::assertSame(RobotsTxtCache::DEFAULT_MINUTES, RobotsTxtCache::minutes(null));
        self::assertSame(15, RobotsTxtCache::minutes(15));
        self::assertSame(15, RobotsTxtCache::minutes('15'));
        self::assertSame(0, RobotsTxtCache::minutes(0));
        self::assertSame(RobotsTxtCache::DEFAULT_MINUTES, RobotsTxtCache::minutes('soon'));
        self::assertSame(RobotsTxtCache::DEFAULT_MINUTES, RobotsTxtCache::minutes(1.5));
    }
}
