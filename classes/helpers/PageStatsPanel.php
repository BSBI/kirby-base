<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use Closure;
use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Toolkit\I18n;

/**
 * What a page's Stats tab shows: its visitors and page views from Fathom, for
 * each language that has its own content, under that language's address.
 *
 * Used by the `pagestats` section (sections/pagestats.php), whose data the
 * Panel fetches only when the tab is opened. Shown to the Stats roles
 * (`fathom.panelRoles`) when `fathom.showPanel` is on. Figures are kept in the
 * Stats area's `fathom` cache for StatsDashboard::CURRENT_MINUTES, per page and
 * address. See documentation/fathom.md, "Figures for each page".
 */
final readonly class PageStatsPanel
{
    /**
     * @param App $kirby
     * @param mixed $fathomConfig the 'fathom' option
     * @param Closure(string, string): array{0: int, 1: mixed}|null $transport the Fathom
     *        HTTP transport (see FathomClient); injectable for tests
     */
    public function __construct(
        private App $kirby,
        private mixed $fathomConfig,
        private ?Closure $transport = null,
    ) {
    }

    /**
     * The panel for the current site's config.
     *
     * @param App $kirby
     * @return self
     */
    public static function forSite(App $kirby): self
    {
        return new self($kirby, $kirby->option('fathom'));
    }

    /**
     * The tab's data for a page, for the current user.
     *
     * @param Page $page
     * @param DateTimeImmutable $now
     * @param bool $refresh true to ask Fathom again rather than use kept figures
     * @return array{state: string, message: string, updated: string, fathomUrl: string,
     *     languages: list<array{code: string, name: string, path: string,
     *     periods: list<array{label: string, from: string, visitors: int|null, pageviews: int}>}>}
     */
    public function props(Page $page, DateTimeImmutable $now, bool $refresh): array
    {
        if (!StatsPanel::isEnabled($this->fathomConfig)) {
            return self::result('off', self::text('off', 'Page figures are not switched on for this site.'));
        }
        $roles = StatsPanel::rolesFromConfig($this->fathomConfig);
        if (!StatsPanel::isAllowed($this->kirby->user()?->role()->id(), $roles)) {
            return self::result('not-allowed', self::text(
                'notAllowed',
                'Page figures are shown to the roles that can see the Stats area.'
            ));
        }

        $settings = FathomSettings::fromConfig($this->fathomConfig);
        if (!$settings->hasApiAccess()) {
            return self::result('no-token', self::text(
                'noToken',
                'Page figures need a Fathom API token (see kirby-base documentation/fathom.md).'
            ));
        }

        $report = new PageStatsReport(new FathomClient($settings, $this->transport), $settings->hostname());
        $cache = $this->kirby->cache(StatsPanel::CACHE);
        $languages = [];
        $updated = '';
        try {
            foreach ($this->addresses($page) as $address) {
                $key = 'page-' . md5($page->id() . '|' . $address['code'] . '|' . $address['path']);
                $kept = $refresh ? null : $cache->get($key);
                if (!is_array($kept) || !isset($kept['periods'], $kept['updated'])) {
                    $kept = ['periods' => $report->periods($address['path'], $now), 'updated' => $now->format('Y-m-d H:i')];
                    $cache->set($key, $kept, StatsDashboard::CURRENT_MINUTES);
                }
                /** @var array{periods: list<array{label: string, from: string, visitors: int|null, pageviews: int}>, updated: string} $kept */
                $languages[] = $address + ['periods' => $kept['periods']];
                $updated = $updated === '' ? $kept['updated'] : min($updated, $kept['updated']);
            }
        } catch (FathomApiException $e) {
            return self::result('error', self::text('error', 'Fathom could not be reached:') . ' ' . $e->getMessage());
        }

        return [
            'state'     => 'ready',
            'message'   => '',
            'updated'   => $updated,
            'fathomUrl' => $settings->dashboardUrl(),
            'languages' => $languages,
        ];
    }

    /**
     * The page's address in each language that has its own content, the
     * default language first. The default language always counts; another counts only with its own
     * content file, since otherwise its address shows the default's text.
     *
     * @param Page $page
     * @return list<array{code: string, name: string, path: string}>
     */
    public function addresses(Page $page): array
    {
        if (!$this->kirby->multilang()) {
            return [['code' => '', 'name' => '', 'path' => self::path($page->url())]];
        }

        // The default language first, then the others in Kirby's order (which
        // follows the language files, so Welsh can come before English)
        $languages = $this->kirby->languages()->values();
        usort($languages, static fn ($a, $b): int => (int)$b->isDefault() <=> (int)$a->isDefault());

        $addresses = [];
        foreach ($languages as $language) {
            $code = $language->code();
            if (!$language->isDefault() && !$page->translation($code)->exists()) {
                continue;
            }
            $addresses[] = ['code' => $code, 'name' => $language->name(), 'path' => self::path($page->url($code))];
        }
        return $addresses;
    }

    /**
     * @param string $url
     * @return string the URL's path, '/' for the site's root
     */
    private static function path(string $url): string
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        return $path === '' ? '/' : $path;
    }

    /**
     * @param string $state
     * @param string $message
     * @return array{state: string, message: string, updated: string, fathomUrl: string, languages: list<never>}
     */
    private static function result(string $state, string $message): array
    {
        return ['state' => $state, 'message' => $message, 'updated' => '', 'fathomUrl' => '', 'languages' => []];
    }

    /**
     * A Panel string in the user's language.
     *
     * @param string $key
     * @param string $fallback the English text
     * @return string
     */
    public static function text(string $key, string $fallback): string
    {
        $text = I18n::translate('kirby-base.pagestats.' . $key, $fallback);
        return is_string($text) ? $text : $fallback;
    }
}
