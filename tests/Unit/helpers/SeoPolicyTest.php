<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\RobotsTxtMatcher;
use BSBI\WebBase\helpers\SeoPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SeoPolicy: the pure decisions behind sitemap inclusion and the
 * robots noindex meta tag.
 *
 * The flagship regression is nested pages (e.g. customer order pages living at
 * checkout/<uuid>) leaking into sitemap.xml because the exclusion list holds
 * template names but was previously matched against the page uri only.
 */
final class SeoPolicyTest extends TestCase
{
    /** @var list<string> */
    private const array IGNORE = ['login', 'order', 'checkout', 'basket_item'];

    public function testExcludesNestedPageByTemplateEvenWhenUriDiffers(): void
    {
        // An order page: uri is checkout/<uuid>, template is 'order'.
        self::assertTrue(
            SeoPolicy::isExcludedFromSitemap(
                'checkout/21e41bb1-a230-4a3d-9874-df05771e7303',
                'order',
                null,
                self::IGNORE
            )
        );
    }

    public function testExcludesTopLevelPageByUri(): void
    {
        self::assertTrue(
            SeoPolicy::isExcludedFromSitemap('login', 'login', null, self::IGNORE)
        );
    }

    public function testDoesNotExcludeOrdinaryPage(): void
    {
        self::assertFalse(
            SeoPolicy::isExcludedFromSitemap('about/history', 'default', null, self::IGNORE)
        );
    }

    public function testExcludesMembersAreaPages(): void
    {
        self::assertTrue(
            SeoPolicy::isExcludedFromSitemap('members/updates', 'default', null, self::IGNORE)
        );
    }

    public function testExcludesPageFlaggedNoindex(): void
    {
        self::assertTrue(
            SeoPolicy::isExcludedFromSitemap('news/some-post', 'default', 'noindex', self::IGNORE)
        );
    }

    public function testDoesNotExcludeWhenMetaRobotsIsIndex(): void
    {
        self::assertFalse(
            SeoPolicy::isExcludedFromSitemap('news/some-post', 'default', 'index', self::IGNORE)
        );
    }

    public function testIsNoindexTemplateMatchesListedTemplate(): void
    {
        self::assertTrue(SeoPolicy::isNoindexTemplate('order', ['order', 'checkout']));
    }

    public function testIsNoindexTemplateRejectsUnlistedTemplate(): void
    {
        self::assertFalse(SeoPolicy::isNoindexTemplate('default', ['order', 'checkout']));
    }

    public function testIsNoindexTemplateWithEmptyListIsFalse(): void
    {
        self::assertFalse(SeoPolicy::isNoindexTemplate('order', []));
    }

    public function testCanonicalUrlIsThePageUrlWithoutAQueryString(): void
    {
        self::assertSame('https://example.org/guides', SeoPolicy::canonicalUrl('https://example.org/guides', 1));
    }

    public function testCanonicalUrlKeepsTheListingPageBeyondTheFirst(): void
    {
        // Each page of a paginated listing is its own canonical page: pointing
        // page 2 at page 1 would hide everything listed after page 1.
        self::assertSame('https://example.org/news?page=3', SeoPolicy::canonicalUrl('https://example.org/news', 3));
        self::assertSame('https://example.org/news', SeoPolicy::canonicalUrl('https://example.org/news', 0));
    }

    /**
     * The robots.txt rules bsbi-web serves search engines, in short.
     */
    private const string ROBOTS = "User-agent: *\nDisallow: /panel/\nDisallow: /search\$\nDisallow: /search?\n"
        . "Disallow: /members/\nDisallow: /user-status\$\n\nUser-agent: GPTBot\nDisallow: /\n";

    public function testAPageSearchEnginesMayNotFetchIsLeftOutOfTheSitemap(): void
    {
        // bsbi-web: the sitemap listed /search after robots.txt blocked it, and
        // Search Console reported "Indexed, though blocked by robots.txt".
        $robots = RobotsTxtMatcher::fromText(self::ROBOTS);

        self::assertTrue(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/search'));
        self::assertTrue(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/members/updates'));
        self::assertTrue(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/user-status'));
    }

    public function testOrdinaryPagesStayInTheSitemap(): void
    {
        $robots = RobotsTxtMatcher::fromText(self::ROBOTS);

        self::assertFalse(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org'), 'the home page');
        self::assertFalse(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/'));
        self::assertFalse(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/search-tips'), '/search$ is only /search');
        self::assertFalse(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/members'), '/members/ is below it');
        self::assertFalse(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/about'), 'blocked for GPTBot only');
    }

    public function testASiteInASubfolderIsMatchedOnItsFullPath(): void
    {
        $robots = RobotsTxtMatcher::fromText("User-agent: *\nDisallow: /site/search\$\n");

        self::assertTrue(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/site/search'));
        self::assertFalse(SeoPolicy::isBlockedForSearchEngines($robots, 'https://example.org/site/about'));
    }
}
