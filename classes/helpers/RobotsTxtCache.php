<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use Closure;
use Kirby\Cache\Cache;
use Kirby\Cms\App;
use Throwable;

/**
 * Keeps the built robots.txt, so it isn't rebuilt on every request.
 *
 * Building it reads every page of the site (CrawlerPageScanner over
 * site()->index()). On a large site that costs seconds and hundreds of MB, and
 * robots.txt is fetched constantly by crawlers. It is also built for the Stats
 * area and the daily Cloudflare snapshot (CrawlerTrafficReport::forSite()).
 *
 * The text is kept for 'crawlers.cacheMinutes' (default 60; 0 turns caching
 * off), one copy per language, and dropped whenever a page or the site changes
 * (the page.*:after and site.*:after hooks), so a new password, role
 * restriction or AI access decision shows at once. A config change shows once
 * the copy expires. Crawlers keep their own copy for up to a day anyway.
 */
final readonly class RobotsTxtCache
{
    /** The plugin cache ('cache.robots' option). */
    public const string CACHE = 'open-foundations.kirby-base.robots';

    public const int DEFAULT_MINUTES = 60;

    /**
     * @param Cache $cache where the text is kept
     * @param int $minutes how long a copy is kept; 0 or less builds it every time
     */
    public function __construct(private Cache $cache, private int $minutes)
    {
    }

    /**
     * The cache for the current site, set from its 'crawlers.cacheMinutes' option.
     *
     * @param App $kirby
     * @return self
     */
    public static function forSite(App $kirby): self
    {
        $crawlers = $kirby->option('crawlers', []);
        $minutes = is_array($crawlers) ? self::minutes($crawlers['cacheMinutes'] ?? null) : self::DEFAULT_MINUTES;
        return new self($kirby->cache(self::CACHE), $minutes);
    }

    /**
     * @param mixed $value the 'crawlers.cacheMinutes' option
     * @return int a whole number of minutes, or the default when it isn't one
     */
    public static function minutes(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int)trim($value);
        }
        return self::DEFAULT_MINUTES;
    }

    /**
     * The kept robots.txt, or a newly built one (which is then kept).
     *
     * @param string $languageCode the language it is built for ('' on a single-language site)
     * @param string $additionalRules the robots-txt-additional lines it is built with
     * @param Closure(): string $build builds the text
     * @return string
     */
    public function get(string $languageCode, string $additionalRules, Closure $build): string
    {
        if ($this->minutes <= 0) {
            return $build();
        }
        $key = 'robots-' . ($languageCode === '' ? 'default' : $languageCode) . '-' . md5($additionalRules);
        $kept = $this->cache->get($key);
        if (is_string($kept) && $kept !== '') {
            return $kept;
        }
        $text = $build();
        $this->cache->set($key, $text, $this->minutes);
        return $text;
    }

    /**
     * Drop every kept copy. Never fails: a cache error must not stop a page save.
     *
     * @param App $kirby
     * @return void
     */
    public static function forget(App $kirby): void
    {
        try {
            $kirby->cache(self::CACHE)->flush();
        } catch (Throwable) {
            // The copy expires by itself.
        }
    }
}
