<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

/**
 * Pure decisions for search-engine visibility: whether a page belongs in
 * sitemap.xml and whether it should carry a robots "noindex" meta tag.
 *
 * The exclusion lists hold page *template* names. Historically the sitemap
 * matched them against the page uri only, which silently let nested pages
 * (e.g. customer order pages at checkout/<uuid>, whose template is `order`)
 * leak into the sitemap and thence into search results. These helpers match
 * on both uri and template so nested pages are excluded correctly.
 */
final class SeoPolicy
{
    /**
     * Decide whether a page should be omitted from sitemap.xml.
     *
     * @param string $uri the page uri (path relative to site root, no leading slash)
     * @param string $template the page's intended template name
     * @param string|null $metaRobots the page's meta_robots field value, if any
     * @param list<string> $ignore uris and/or template names to exclude
     * @return bool true if the page must not appear in the sitemap
     */
    public static function isExcludedFromSitemap(
        string $uri,
        string $template,
        ?string $metaRobots,
        array $ignore
    ): bool {
        if (in_array($uri, $ignore, true)) {
            return true;
        }

        if (in_array($template, $ignore, true)) {
            return true;
        }

        if (str_starts_with($uri, 'members/')) {
            return true;
        }

        return $metaRobots === 'noindex';
    }

    /**
     * Whether robots.txt asks search engines not to fetch a URL, so the sitemap
     * mustn't list it: a sitemap that lists a blocked page makes Search Console
     * report "Indexed, though blocked by robots.txt". Search engines follow the
     * '*' group (or their own, if robots.txt has one), so Googlebot stands for
     * them; groups for AI crawlers don't count.
     *
     * @param RobotsTxtMatcher $robots the site's robots.txt
     * @param string $url the page's full URL
     * @return bool
     */
    public static function isBlockedForSearchEngines(RobotsTxtMatcher $robots, string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        return !$robots->isAllowed('Googlebot', $path);
    }

    /**
     * Decide whether a page's template means it should emit a robots noindex tag.
     *
     * @param string $template the page's intended template name
     * @param list<string> $noindexTemplates template names that must never be indexed
     * @return bool true if the page should carry <meta name="robots" content="noindex">
     */
    public static function isNoindexTemplate(string $template, array $noindexTemplates): bool
    {
        return in_array($template, $noindexTemplates, true);
    }

    /**
     * The canonical URL of a page: its own URL with no query string, except
     * the page number of a paginated listing beyond the first, since each
     * page of a listing shows different items.
     *
     * @param string $pageUrl the page's URL, without a query string
     * @param int $paginationPage the listing page being shown (1 or less for the first)
     * @return string
     */
    public static function canonicalUrl(string $pageUrl, int $paginationPage): string
    {
        return $paginationPage > 1 ? $pageUrl . '?page=' . $paginationPage : $pageUrl;
    }
}
