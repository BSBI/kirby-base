<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use BSBI\WebBase\models\CrawlerTrafficMonth;
use DateTimeImmutable;
use DateTimeZone;
use Kirby\Cms\App;

/**
 * Crawler requests to the site, from Cloudflare's GraphQL Analytics API.
 *
 * Cloudflare keeps about 31 days of history on the free plan, so finished
 * days are saved (snapshot()) and months are built from the saved days
 * (forMonth()). Crawlers are recognised by the tokens in the crawler policy's
 * bot list, matched in the user agent. User agents are often faked (scanners
 * calling themselves Googlebot), so only requests Cloudflare verified as that
 * crawler are counted; the rest are counted as "unverified". Days are UTC.
 * See documentation/cloudflare.md.
 */
final readonly class CrawlerTrafficReport
{
    /** Finished days still safely within Cloudflare's history. */
    public const int HISTORY_DAYS = 30;

    /** Rows asked for per day; a day that returns this many may be cut short. */
    public const int ROW_LIMIT = 5000;

    /** How many top pages to keep. */
    public const int TOP_PAGES = 10;

    /** The status sent when a request is refused, by Cloudflare or by the server. */
    private const int REFUSED_STATUS = 403;

    /**
     * Each AI company's crawlers and the domains its tools send visitors from,
     * to compare crawling with click-throughs (domains as in AiReferralReport).
     *
     * @var array<string, array{bots: list<string>, domains: list<string>}>
     */
    public const array COMPANIES = [
        'OpenAI'     => [
            'bots'    => ['GPTBot', 'ChatGPT-User', 'OAI-SearchBot'],
            'domains' => ['chatgpt.com', 'chat.openai.com'],
        ],
        'Anthropic'  => [
            'bots'    => ['ClaudeBot', 'Claude-User', 'Claude-SearchBot', 'Claude-Web', 'anthropic-ai'],
            'domains' => ['claude.ai'],
        ],
        'Perplexity' => ['bots' => ['PerplexityBot', 'Perplexity-User'], 'domains' => ['perplexity.ai']],
        'Mistral'    => ['bots' => ['MistralAI-User'], 'domains' => ['chat.mistral.ai']],
        'Meta'       => [
            'bots'    => ['Meta-ExternalAgent', 'Meta-ExternalFetcher', 'FacebookBot'],
            'domains' => ['meta.ai'],
        ],
    ];

    /**
     * @param CloudflareClient $client the site's Cloudflare API client
     * @param CrawlerDayStore $store where finished days are saved
     * @param CrawlerPolicy $policy the site's crawler policy, for the bot list and audiences
     * @param RobotsTxtMatcher $robots the site's robots.txt as it is served now
     * @param string $zoneId the Cloudflare zone ID
     * @param string $hostname the site's hostname within the zone
     */
    public function __construct(
        private CloudflareClient $client,
        private CrawlerDayStore $store,
        private CrawlerPolicy $policy,
        private RobotsTxtMatcher $robots,
        private string $zoneId,
        private string $hostname,
    ) {
    }

    /**
     * The report for the current site: its 'cloudflare' and 'crawlers' options,
     * its robots.txt as served, and daily files in the logs folder.
     *
     * @param App $kirby
     * @return self
     * @throws \InvalidArgumentException if the 'cloudflare' or 'crawlers' option is invalid
     */
    public static function forSite(App $kirby): self
    {
        $settings = CloudflareSettings::fromConfig(
            $kirby->option('cloudflare'),
            (string)parse_url($kirby->site()->url(), PHP_URL_HOST)
        );
        $crawlers = $kirby->option('crawlers', []);
        $additional = snippet('robots-txt-additional', [], true);
        $robotsTxt = (new KirbyInternalHelper())->getRobotsTxt(is_string($additional) ? $additional : '');

        return new self(
            new CloudflareClient($settings),
            new CrawlerDayStore(rtrim((string)$kirby->root('logs'), '/') . '/cloudflare'),
            CrawlerPolicy::fromConfig(is_array($crawlers) ? $crawlers : []),
            RobotsTxtMatcher::fromText($robotsTxt),
            $settings->zoneId(),
            $settings->hostname()
        );
    }

    /**
     * Save finished days not yet saved, newest first, within Cloudflare's history.
     *
     * @param DateTimeImmutable $now
     * @param int $maxDays at most this many days are fetched (one API request each)
     * @return int the number of days fetched
     * @throws CloudflareApiException if the API can't be called or answers with an error
     * @throws \RuntimeException if a day can't be saved
     */
    public function snapshot(DateTimeImmutable $now, int $maxDays = self::HISTORY_DAYS): int
    {
        $today = $now->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
        $fetched = 0;
        for ($back = 1; $back <= self::HISTORY_DAYS && $fetched < $maxDays; $back++) {
            $day = $today->modify("-{$back} day");
            if ($this->store->has($day->format('Y-m-d'))) {
                continue;
            }
            $rows = $this->fetchDay($day);
            $this->store->save($day->format('Y-m-d'), $rows, count($rows) >= self::ROW_LIMIT);
            $fetched++;
        }
        return $fetched;
    }

    /**
     * A month's figures, from the saved days.
     *
     * @param int $year
     * @param int $month 1–12
     * @param DateTimeImmutable|null $now to count only the days so far in the current month (default: now)
     * @return CrawlerTrafficMonth
     */
    public function forMonth(int $year, int $month, ?DateTimeImmutable $now = null): CrawlerTrafficMonth
    {
        $utc = new DateTimeZone('UTC');
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $utc);
        $daysInMonth = (int)$start->format('t');
        $today = ($now ?? new DateTimeImmutable('now', $utc))->setTimezone($utc)->format('Y-m-d');
        if ($start->format('Y-m') === substr($today, 0, 7)) {
            $daysInMonth = max(0, (int)substr($today, 8, 2) - 1);
        }

        /** @var array<string, array{requests: int, blockedByCloudflare: int, refusedByServer: int,
         *     againstRobots: int, unverified: int}> $audiences */
        $audiences = [];
        foreach (CrawlerAudience::cases() as $audience) {
            $audiences[$audience->value] = self::emptyCounts();
        }
        $bots = [];
        $topPages = [];
        $againstRobots = [];
        $daysCovered = 0;
        $incomplete = [];

        for ($d = 0; $d < (int)$start->format('t'); $d++) {
            $day = $start->modify("+{$d} day")->format('Y-m-d');
            $saved = $this->store->load($day);
            if ($saved === null) {
                continue;
            }
            $daysCovered++;
            if ($saved['incomplete']) {
                $incomplete[] = $day;
            }
            foreach ($saved['rows'] as [$agent, $path, $status, $count, $originStatus, $verified]) {
                $token = $this->botFor($agent);
                if ($token === null) {
                    continue;
                }
                $audience = $this->policy->bots()[$token]->value;
                $bots[$token] ??= ['audience' => $audience] + self::emptyCounts();
                $audiences[$audience] ??= self::emptyCounts();
                if ($verified === '') {
                    // a known crawler's name that Cloudflare couldn't verify: often an impostor
                    $bots[$token]['unverified'] += $count;
                    $audiences[$audience]['unverified'] += $count;
                    continue;
                }
                $bots[$token]['requests'] += $count;
                $audiences[$audience]['requests'] += $count;
                if ($status === self::REFUSED_STATUS) {
                    // the server refused it if it answered 403 itself; otherwise Cloudflare did
                    $where = $originStatus === self::REFUSED_STATUS ? 'refusedByServer' : 'blockedByCloudflare';
                    $bots[$token][$where] += $count;
                    $audiences[$audience][$where] += $count;
                    continue;
                }
                $topPages[$path] = ($topPages[$path] ?? 0) + $count;
                if (!$this->robots->isAllowed($token, $path)) {
                    $bots[$token]['againstRobots'] += $count;
                    $audiences[$audience]['againstRobots'] += $count;
                    $againstRobots[$path] = ($againstRobots[$path] ?? 0) + $count;
                }
            }
        }

        uasort($bots, static fn (array $a, array $b): int => $b['requests'] <=> $a['requests']);
        $companies = [];
        foreach (self::COMPANIES as $company => $members) {
            $companies[$company] = array_sum(array_map(
                static fn (string $token): int => $bots[$token]['requests'] ?? 0,
                $members['bots']
            ));
        }

        return new CrawlerTrafficMonth(
            $start->format('Y-m'),
            $daysCovered,
            $daysInMonth,
            $incomplete,
            $audiences,
            $bots,
            self::top($topPages),
            self::top($againstRobots),
            $companies
        );
    }

    /**
     * One day's requests from known crawlers.
     *
     * @param DateTimeImmutable $day midnight UTC
     * @return list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: string}>
     *     user agent, path, status, count, the server's status, the verified-bot category
     * @throws CloudflareApiException
     */
    private function fetchDay(DateTimeImmutable $day): array
    {
        $agents = [];
        foreach (array_keys($this->policy->bots()) as $token) {
            $agents[$token] = true;
            $agents[strtolower($token)] = true;
        }
        $clauses = implode(', ', array_map(
            static fn (string $token): string => '{userAgent_like: ' . self::literal('%' . $token . '%') . '}',
            array_keys($agents)
        ));

        $query = sprintf(
            '{ viewer { zones(filter: {zoneTag: %s}) { httpRequestsAdaptiveGroups('
            . 'filter: {AND: [{datetime_geq: %s, datetime_lt: %s, requestSource: "eyeball", '
            . 'clientRequestHTTPHost: %s}, {OR: [%s]}]}, limit: %d, orderBy: [count_DESC]) '
            . '{ count dimensions { userAgent clientRequestPath edgeResponseStatus originResponseStatus '
            . 'verifiedBotCategory } } } } }',
            self::literal($this->zoneId),
            self::literal($day->format('Y-m-d\TH:i:s\Z')),
            self::literal($day->modify('+1 day')->format('Y-m-d\TH:i:s\Z')),
            self::literal($this->hostname),
            $clauses,
            self::ROW_LIMIT
        );

        $data = $this->client->query($query);
        $viewer = is_array($data['viewer'] ?? null) ? $data['viewer'] : [];
        $zones = is_array($viewer['zones'] ?? null) ? $viewer['zones'] : [];
        $zone = is_array($zones[0] ?? null) ? $zones[0] : [];
        $groups = $zone['httpRequestsAdaptiveGroups'] ?? [];
        if (!is_array($groups)) {
            throw new CloudflareApiException("Cloudflare's API sent an unexpected response.");
        }

        $rows = [];
        foreach ($groups as $group) {
            if (!is_array($group) || !is_array($group['dimensions'] ?? null)) {
                continue;
            }
            $dimensions = $group['dimensions'];
            $rows[] = [
                is_string($dimensions['userAgent'] ?? null) ? $dimensions['userAgent'] : '',
                is_string($dimensions['clientRequestPath'] ?? null) ? $dimensions['clientRequestPath'] : '',
                is_numeric($dimensions['edgeResponseStatus'] ?? null) ? (int)$dimensions['edgeResponseStatus'] : 0,
                is_numeric($group['count'] ?? null) ? (int)$group['count'] : 0,
                is_numeric($dimensions['originResponseStatus'] ?? null) ? (int)$dimensions['originResponseStatus'] : 0,
                is_string($dimensions['verifiedBotCategory'] ?? null) ? $dimensions['verifiedBotCategory'] : '',
            ];
        }
        return $rows;
    }

    /**
     * The known bot a user agent belongs to: the longest token it contains,
     * ignoring case (so 'Applebot-Extended' wins over 'Applebot').
     *
     * @param string $agent
     * @return string|null the bot's token, or null if it isn't a known bot
     */
    private function botFor(string $agent): ?string
    {
        $match = null;
        foreach (array_keys($this->policy->bots()) as $token) {
            if (stripos($agent, $token) !== false && ($match === null || strlen($token) > strlen($match))) {
                $match = $token;
            }
        }
        return $match;
    }

    /**
     * Zero for each count kept per audience and per bot.
     *
     * @return array{requests: int, blockedByCloudflare: int, refusedByServer: int, againstRobots: int,
     *     unverified: int}
     */
    private static function emptyCounts(): array
    {
        return [
            'requests'            => 0,
            'blockedByCloudflare' => 0,
            'refusedByServer'     => 0,
            'againstRobots'       => 0,
            'unverified'          => 0,
        ];
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int> the TOP_PAGES largest, largest first
     */
    private static function top(array $counts): array
    {
        arsort($counts);
        return array_slice($counts, 0, self::TOP_PAGES, true);
    }

    /**
     * A GraphQL string literal (JSON's string syntax is valid GraphQL).
     *
     * @param string $value
     * @return string
     */
    private static function literal(string $value): string
    {
        return (string)json_encode($value, JSON_UNESCAPED_SLASHES);
    }
}
