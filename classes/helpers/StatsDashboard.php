<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use BSBI\WebBase\models\SiteStatsPeriod;
use DateTimeImmutable;
use Kirby\Cache\Cache;

/**
 * The data behind the Panel's Stats view: visitors and page views, visits
 * from AI tools by month, the site's crawler policy, and (with Cloudflare)
 * what the crawlers actually fetched.
 *
 * Fathom figures are cached so the Panel doesn't call the API on every view
 * (each request counts towards the account's pageviews and rate limit):
 * - visitors and page views, and the current month's AI figures: CURRENT_MINUTES;
 * - finished months: kept indefinitely, as they no longer change.
 * A refresh re-fetches the current figures only.
 *
 * Cloudflare keeps only about 31 days, so finished days are saved to disk:
 * a view saves up to SNAPSHOT_DAYS_PER_VIEW missing days, at most once every
 * SNAPSHOT_MINUTES (or on refresh). A daily cron job should do the rest.
 */
final readonly class StatsDashboard
{
    /** How long current figures are kept before Fathom is asked again. */
    public const int CURRENT_MINUTES = 30;

    /** Finished months shown before the current one. */
    public const int PAST_MONTHS = 3;

    /** The most days a Panel view fetches from Cloudflare (one request each). */
    public const int SNAPSHOT_DAYS_PER_VIEW = 5;

    /** How long after one attempt a view waits before asking Cloudflare again. */
    public const int SNAPSHOT_MINUTES = 60;

    /**
     * @param FathomSettings $settings the site's Fathom settings
     * @param SiteStatsReport $siteStats visitors and page views
     * @param AiReferralReport $aiReferrals visits from AI tools
     * @param Cache $cache where Fathom figures are kept between views
     * @param CrawlerPolicy|null $crawlerPolicy the site's crawler policy, if its config is valid
     * @param CrawlerTrafficReport|null $crawlerTraffic crawler requests from Cloudflare, if configured
     * @param string $cloudflareNotice what to show when Cloudflare isn't configured
     * @param EventReport|null $events the site's Fathom events, for the Outcomes card
     */
    public function __construct(
        private FathomSettings $settings,
        private SiteStatsReport $siteStats,
        private AiReferralReport $aiReferrals,
        private Cache $cache,
        private ?CrawlerPolicy $crawlerPolicy,
        private ?CrawlerTrafficReport $crawlerTraffic = null,
        private string $cloudflareNotice = '',
        private ?EventReport $events = null,
    ) {
    }

    /**
     * Everything the Stats view shows.
     *
     * @param DateTimeImmutable $now
     * @param bool $refresh true to re-fetch the current figures rather than use the cache
     * @return array{configured: bool, notice: string, updated: string, fathomUrl: string,
     *     periods: list<array<string, mixed>>, aiMonths: list<array<string, mixed>>,
     *     crawlerAudiences: list<array<string, mixed>>,
     *     cloudflare: array{configured: bool, notice: string, months: list<array<string, mixed>>},
     *     events: array{names: list<string>, notice: string, months: list<array<string, mixed>>}}
     */
    public function props(DateTimeImmutable $now, bool $refresh = false): array
    {
        $configured = $this->settings->hasApiAccess();
        $fathom = $configured
            ? $this->fathomFigures($now, $refresh)
            : [
                'notice'   => 'Fathom statistics need an API token in site/config/fathom.php '
                    . '(see kirby-base documentation/fathom.md).',
                'updated'  => '',
                'periods'  => [],
                'aiMonths' => [],
            ];

        return [
            'configured'       => $configured,
            'notice'           => $fathom['notice'],
            'updated'          => $fathom['updated'],
            'fathomUrl'        => $this->settings->dashboardUrl(),
            'periods'          => $fathom['periods'],
            'aiMonths'         => $fathom['aiMonths'],
            'crawlerAudiences' => $this->crawlerAudiences(),
            'cloudflare'       => $this->cloudflareFigures($now, $refresh, $fathom['aiMonths']),
            'events'           => $configured ? $this->eventFigures($now, $refresh) : self::noEvents(''),
        ];
    }

    /**
     * Fathom's figures, or the reason they're missing.
     *
     * @param DateTimeImmutable $now
     * @param bool $refresh
     * @return array{notice: string, updated: string, periods: list<array<string, mixed>>,
     *     aiMonths: list<array<string, mixed>>}
     */
    private function fathomFigures(DateTimeImmutable $now, bool $refresh): array
    {
        try {
            $site = $this->siteStatsFigures($now, $refresh);
            $aiMonths = [];
            $month = $now->modify('first day of this month')->setTime(0, 0);
            for ($i = 0; $i <= self::PAST_MONTHS; $i++) {
                $aiMonths[] = $this->aiMonthFigures($month, $i === 0, $refresh);
                $month = $month->modify('-1 month');
            }
            return [
                'notice'   => '',
                'updated'  => $site['updated'],
                'periods'  => $site['periods'],
                'aiMonths' => $aiMonths,
            ];
        } catch (FathomApiException $e) {
            return [
                'notice'   => 'Fathom could not be reached: ' . $e->getMessage(),
                'updated'  => '',
                'periods'  => [],
                'aiMonths' => [],
            ];
        }
    }

    /**
     * Crawler requests from Cloudflare for the same months as the AI figures,
     * each with its AI companies' crawls against their tools' click-throughs.
     *
     * @param DateTimeImmutable $now
     * @param bool $refresh true to ask Cloudflare for missing days now
     * @param list<array<string, mixed>> $aiMonths Fathom's months, for click-throughs
     * @return array{configured: bool, notice: string, months: list<array<string, mixed>>}
     */
    private function cloudflareFigures(DateTimeImmutable $now, bool $refresh, array $aiMonths): array
    {
        if ($this->crawlerTraffic === null) {
            return ['configured' => false, 'notice' => $this->cloudflareNotice, 'months' => []];
        }

        $notice = '';
        if ($refresh || $this->cache->get('cf-snapshot') === null) {
            $this->cache->set('cf-snapshot', $now->format('Y-m-d H:i'), self::SNAPSHOT_MINUTES);
            try {
                $this->crawlerTraffic->snapshot($now, self::SNAPSHOT_DAYS_PER_VIEW);
            } catch (CloudflareApiException | \RuntimeException $e) {
                $notice = 'Cloudflare could not be reached: ' . $e->getMessage();
            }
        }

        $visitsByDomain = [];
        foreach ($aiMonths as $aiMonth) {
            $domains = $aiMonth['aiDomainVisits'] ?? [];
            $key = is_string($aiMonth['month'] ?? null) ? $aiMonth['month'] : '';
            $visitsByDomain[$key] = is_array($domains) ? $domains : [];
        }

        $months = [];
        $month = $now->modify('first day of this month')->setTime(0, 0);
        for ($i = 0; $i <= self::PAST_MONTHS; $i++) {
            $figures = $this->crawlerTraffic
                ->forMonth((int)$month->format('Y'), (int)$month->format('n'), $now)
                ->toArray();
            $domains = $visitsByDomain[is_string($figures['month']) ? $figures['month'] : ''] ?? [];
            $companyCrawls = is_array($figures['companyCrawls']) ? $figures['companyCrawls'] : [];
            $figures['companies'] = [];
            foreach (CrawlerTrafficReport::COMPANIES as $company => $members) {
                $visits = 0;
                foreach ($members['domains'] as $domain) {
                    $visits += is_numeric($domains[$domain] ?? null) ? (int)$domains[$domain] : 0;
                }
                $figures['companies'][] = [
                    'name'   => $company,
                    'crawls' => is_int($companyCrawls[$company] ?? null) ? $companyCrawls[$company] : 0,
                    'visits' => $visits,
                ];
            }
            $figures['partial'] = $i === 0;
            $months[] = $figures;
            $month = $month->modify('-1 month');
        }

        return ['configured' => true, 'notice' => $notice, 'months' => $months];
    }

    /**
     * Visitors and page views, cached for CURRENT_MINUTES.
     *
     * @param DateTimeImmutable $now
     * @param bool $refresh
     * @return array{periods: list<array<string, mixed>>, updated: string}
     * @throws FathomApiException
     */
    private function siteStatsFigures(DateTimeImmutable $now, bool $refresh): array
    {
        $cached = $refresh ? null : $this->cache->get('site-stats');
        if (is_array($cached) && isset($cached['periods'], $cached['updated'])) {
            /** @var array{periods: list<array<string, mixed>>, updated: string} $cached */
            return $cached;
        }
        $figures = [
            'periods' => array_map(
                static fn (SiteStatsPeriod $period): array => $period->toArray(),
                $this->siteStats->periods($now)
            ),
            'updated' => $now->format('Y-m-d H:i'),
        ];
        $this->cache->set('site-stats', $figures, self::CURRENT_MINUTES);
        return $figures;
    }

    /**
     * One month's AI figures: the current month cached for CURRENT_MINUTES,
     * finished months indefinitely (and never refreshed).
     *
     * @param DateTimeImmutable $month the month's first day
     * @param bool $isCurrent whether it is the month in progress
     * @param bool $refresh
     * @return array<string, mixed>
     * @throws FathomApiException
     */
    private function aiMonthFigures(DateTimeImmutable $month, bool $isCurrent, bool $refresh): array
    {
        $key = 'ai-' . $month->format('Y-m');
        $cached = $refresh && $isCurrent ? null : $this->cache->get($key);
        if (is_array($cached) && isset($cached['month'])) {
            /** @var array<string, mixed> $cached */
            return $cached;
        }
        $figures = $this->aiReferrals
            ->forMonth((int)$month->format('Y'), (int)$month->format('n'))
            ->toArray() + ['partial' => $isCurrent];
        $this->cache->set($key, $figures, $isCurrent ? self::CURRENT_MINUTES : 0);
        return $figures;
    }

    /**
     * The configured events for the same months as the AI figures, newest first:
     * the month in progress kept for CURRENT_MINUTES, finished months for good.
     * An error is a notice on the card alone, so the rest of the view still shows.
     *
     * @param DateTimeImmutable $now
     * @param bool $refresh
     * @return array{names: list<string>, notice: string, months: list<array<string, mixed>>}
     */
    private function eventFigures(DateTimeImmutable $now, bool $refresh): array
    {
        $names = $this->settings->events();
        if ($names === [] || $this->events === null) {
            return self::noEvents('');
        }

        $months = [];
        $month = $now->modify('first day of this month')->setTime(0, 0);
        try {
            for ($i = 0; $i <= self::PAST_MONTHS; $i++) {
                $isCurrent = $i === 0;
                $figures = [];
                foreach ($names as $name) {
                    $key = 'event-' . md5($name) . '-' . $month->format('Y-m');
                    $kept = $refresh && $isCurrent ? null : $this->cache->get($key);
                    if (!is_array($kept) || !isset($kept['completions'])) {
                        $kept = $this->events->forMonth($name, $month, $now);
                        $this->cache->set($key, $kept, $isCurrent ? self::CURRENT_MINUTES : 0);
                    }
                    $figures[] = $kept;
                }
                $months[] = ['month' => $month->format('Y-m'), 'partial' => $isCurrent, 'events' => $figures];
                $month = $month->modify('-1 month');
            }
        } catch (FathomApiException $e) {
            return ['names' => $names, 'notice' => 'Fathom could not be reached: ' . $e->getMessage(), 'months' => []];
        }
        return ['names' => $names, 'notice' => '', 'months' => $months];
    }

    /**
     * @param string $notice
     * @return array{names: list<string>, notice: string, months: list<never>}
     */
    private static function noEvents(string $notice): array
    {
        return ['names' => [], 'notice' => $notice, 'months' => []];
    }

    /**
     * The crawler policy's decision for each audience, for the "AI crawlers" panel.
     *
     * @return list<array{key: string, label: string, decision: string, open: bool, bots: int}>
     */
    private function crawlerAudiences(): array
    {
        if ($this->crawlerPolicy === null) {
            return [];
        }
        $botCounts = array_count_values(array_map(
            static fn (CrawlerAudience $audience): string => $audience->value,
            $this->crawlerPolicy->bots()
        ));

        $rows = [];
        foreach (CrawlerAudience::cases() as $audience) {
            $open = $this->crawlerPolicy->isOpenFor($audience);
            $decision = match ($this->crawlerPolicy->decisionFor($audience)) {
                AccessDecision::Open      => 'Allowed',
                AccessDecision::Closed    => 'Not allowed',
                AccessDecision::Undecided => 'To decide (treated as ' . ($open ? 'allowed' : 'not allowed') . ')',
            };
            $rows[] = [
                'key'      => $audience->value,
                'label'    => $audience->label(),
                'decision' => $decision,
                'open'     => $open,
                'bots'     => $botCounts[$audience->value] ?? 0,
            ];
        }
        return $rows;
    }
}
