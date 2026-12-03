<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use Closure;
use Kirby\Cache\Cache;
use Kirby\Cms\App;
use Kirby\Cms\Page;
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
 * off), one copy per language, and dropped when a change could alter it (see
 * hooks()), so a new password, role restriction or AI access decision shows at
 * once. Each copy is also keyed by
 * the 'crawlers' config and the kirby-base version, so a deploy that changes
 * either shows at once too. Crawlers keep their own copy for up to a day anyway.
 */
final readonly class RobotsTxtCache
{
    /** The plugin cache ('cache.robots' option). */
    public const string CACHE = 'open-foundations.kirby-base.robots';

    public const int DEFAULT_MINUTES = 60;

    /**
     * @param Cache $cache where the text is kept
     * @param int $minutes how long a copy is kept; 0 or less builds it every time
     * @param string $fingerprint what the copy was built from (see fingerprint())
     */
    public function __construct(private Cache $cache, private int $minutes, private string $fingerprint = '')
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
        $version = (string)$kirby->plugin('open-foundations/kirby-base')?->version();
        return new self($kirby->cache(self::CACHE), $minutes, self::fingerprint($crawlers, $version));
    }

    /**
     * Identifies the config and code a copy was built from, so a change to
     * either is never served the old copy.
     *
     * @param mixed $crawlers the 'crawlers' option
     * @param string $version the kirby-base version
     * @return string
     */
    public static function fingerprint(mixed $crawlers, string $version): string
    {
        return md5(serialize([$crawlers, $version]));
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
        $key = 'robots-' . ($languageCode === '' ? 'default' : $languageCode)
            . '-' . md5($additionalRules . "\0" . $this->fingerprint);
        $kept = $this->cache->get($key);
        if (is_string($kept) && $kept !== '') {
            return $kept;
        }
        $text = $build();
        $this->cache->set($key, $text, $this->minutes);
        return $text;
    }

    /**
     * The fields whose change can alter robots.txt: a page's restriction and
     * its AI access decisions.
     */
    public const array ROBOTS_FIELDS = ['password', 'requiredRoles', 'requiredRolesUntil', 'aiAnswering', 'aiTraining'];

    /**
     * The hooks that drop the kept copy, for index.php's hooks.
     *
     * Only changes that can alter robots.txt: a page added, removed, moved,
     * renamed, published or unpublished, or given another template; an edit to
     * one of ROBOTS_FIELDS; any site change. Not page.*:after: Kirby fires
     * page.render:after on every page view, which dropped the copy on every
     * view, so robots.txt was rebuilt from the whole site for nearly every
     * request (bsbi-web, 3.81.2 to 3.85.0).
     *
     * @return array<string, \Closure>
     */
    public static function hooks(): array
    {
        // Not static: Kirby binds hook closures to the App
        $forget = function (): void {
            RobotsTxtCache::forget(kirby());
        };
        $hooks = [];
        foreach (['create', 'delete', 'duplicate', 'move', 'changeSlug', 'changeStatus', 'changeTemplate'] as $action) {
            $hooks['page.' . $action . ':after'] = $forget;
        }
        $hooks['page.update:after'] = function (Page $newPage, Page $oldPage): void {
            if (RobotsTxtCache::changesRobots($newPage, $oldPage)) {
                RobotsTxtCache::forget(kirby());
            }
        };
        $hooks['site.update:after'] = $forget;
        return $hooks;
    }

    /**
     * Whether an edit changed one of ROBOTS_FIELDS.
     *
     * @param Page $newPage
     * @param Page $oldPage
     * @return bool
     */
    public static function changesRobots(Page $newPage, Page $oldPage): bool
    {
        $new = $newPage->content()->toArray();
        $old = $oldPage->content()->toArray();
        foreach (self::ROBOTS_FIELDS as $field) {
            $key = strtolower($field);
            if (self::text($new[$key] ?? '') !== self::text($old[$key] ?? '')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param mixed $value a stored field value
     * @return string
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : (string)json_encode($value);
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
