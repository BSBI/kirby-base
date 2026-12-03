<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Exception\PermissionException;

/**
 * The "Stats" side-menu entry in the Panel: visitors and page views from
 * Fathom, visits from AI tools, and the site's crawler policy.
 *
 * Opt-in with `'fathom' => ['showPanel' => true, …]`. Shown to the roles in
 * `fathom.panelRoles` (default admin and editor). See documentation/fathom.md.
 */
final class StatsPanel
{
    /** Roles that see the entry when `fathom.panelRoles` is not set. */
    public const array DEFAULT_ROLES = ['admin', 'editor'];

    /** The Panel path, and the API route that refreshes the figures. */
    public const string SLUG = 'site-stats';

    /** The plugin cache holding Fathom figures (declared as `cache.fathom` in index.php). */
    public const string CACHE = 'open-foundations.kirby-base.fathom';

    /**
     * Whether the site has turned the Stats panel on.
     *
     * @param mixed $fathomConfig the 'fathom' option
     * @return bool
     */
    public static function isEnabled(mixed $fathomConfig): bool
    {
        return is_array($fathomConfig) && ($fathomConfig['showPanel'] ?? false) === true;
    }

    /**
     * The roles allowed to see the Stats panel.
     *
     * @param mixed $fathomConfig the 'fathom' option
     * @return list<string>
     */
    public static function rolesFromConfig(mixed $fathomConfig): array
    {
        $roles = is_array($fathomConfig) ? ($fathomConfig['panelRoles'] ?? null) : null;
        if (!is_array($roles) || $roles === []) {
            return self::DEFAULT_ROLES;
        }
        return array_values(array_filter($roles, is_string(...)));
    }

    /**
     * Whether a role may see the Stats panel.
     *
     * @param string|null $role the current user's role id (null when logged out)
     * @param list<string> $roles the allowed roles
     * @return bool
     */
    public static function isAllowed(?string $role, array $roles): bool
    {
        return $role !== null && in_array($role, $roles, true);
    }

    /**
     * The Panel area definition.
     *
     * @param App $kirby
     * @return array<string, mixed>
     */
    public static function area(App $kirby): array
    {
        // Kirby runs view actions with Closure::call($route), which moves their
        // class scope, so the closures name the class rather than using self::.
        return [
            'label' => 'Stats',
            'icon'  => 'dashboard',
            'link'  => StatsPanel::SLUG,
            'menu'  => fn (): bool => StatsPanel::isAllowed(
                $kirby->user()?->role()->id(),
                StatsPanel::rolesFromConfig($kirby->option('fathom'))
            ),
            'views' => [
                [
                    'pattern' => StatsPanel::SLUG,
                    'action'  => function () use ($kirby): array {
                        return [
                            'component' => 'k-site-stats-view',
                            'title'     => 'Stats',
                            'props'     => StatsPanel::dashboardProps($kirby, false),
                        ];
                    },
                ],
            ],
        ];
    }

    /**
     * The Stats view's data, for the current user.
     *
     * @param App $kirby
     * @param bool $refresh true to re-fetch the current figures
     * @return array<string, mixed>
     * @throws PermissionException if the current user's role may not see the Stats panel
     */
    public static function dashboardProps(App $kirby, bool $refresh): array
    {
        $config = $kirby->option('fathom');
        if (!self::isAllowed($kirby->user()?->role()->id(), self::rolesFromConfig($config))) {
            throw new PermissionException('You are not allowed to see the site stats.');
        }

        $settings = FathomSettings::fromConfig(is_array($config) ? $config : []);
        $client = new FathomClient($settings);
        try {
            $crawlers = $kirby->option('crawlers', []);
            $policy = CrawlerPolicy::fromConfig(is_array($crawlers) ? $crawlers : []);
        } catch (\InvalidArgumentException) {
            $policy = null;
        }

        [$crawlerTraffic, $cloudflareNotice] = self::crawlerTraffic($kirby);

        $dashboard = new StatsDashboard(
            $settings,
            new SiteStatsReport($client),
            new AiReferralReport($client),
            $kirby->cache(self::CACHE),
            $policy,
            $crawlerTraffic,
            $cloudflareNotice,
            new EventReport($client)
        );
        return $dashboard->props(new DateTimeImmutable(), $refresh) + [
            'robotsUrl' => $kirby->site()->url() . '/robots.txt',
        ];
    }

    /**
     * The Cloudflare crawler report, or why there isn't one.
     *
     * @param App $kirby
     * @return array{0: CrawlerTrafficReport|null, 1: string} the report, or null and the reason
     */
    private static function crawlerTraffic(App $kirby): array
    {
        try {
            $settings = CloudflareSettings::fromConfig($kirby->option('cloudflare'));
            if (!$settings->hasApiAccess()) {
                return [null, 'Crawler figures need a Cloudflare zone ID and API token '
                    . '(see kirby-base documentation/cloudflare.md).'];
            }
            return [CrawlerTrafficReport::forSite($kirby), ''];
        } catch (\InvalidArgumentException $e) {
            return [null, 'The cloudflare or crawlers config is invalid: ' . $e->getMessage()];
        }
    }
}
