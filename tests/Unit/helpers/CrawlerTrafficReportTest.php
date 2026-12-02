<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\CloudflareClient;
use BSBI\WebBase\helpers\CloudflareSettings;
use BSBI\WebBase\helpers\CrawlerDayStore;
use BSBI\WebBase\helpers\CrawlerPolicy;
use BSBI\WebBase\helpers\CrawlerTrafficReport;
use BSBI\WebBase\helpers\RobotsTxtMatcher;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CrawlerTrafficReport: daily snapshots of crawler requests from
 * Cloudflare, and the monthly figures built from them.
 */
final class CrawlerTrafficReportTest extends TestCase
{
    private string $dir;

    /** @var list<string> the GraphQL queries sent */
    private array $queries = [];

    /** @var list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: string}>
     *     rows: agent, path, status, count, origin status, Cloudflare's verified-bot category */
    private array $rows = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kb-crawler-' . bin2hex(random_bytes(4));
        $this->queries = [];
        $this->rows = [
            ['Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)', '/plants/', 200, 40, 200, 'AI Crawler'],
            ['Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)', '/robots.txt', 200, 2, 0, 'AI Crawler'],
            // refused at Cloudflare: the request never reached the server
            ['Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)', '/plants/', 403, 5, 0, 'AI Crawler'],
            // refused by the server (e.g. the host's firewall), passed on by Cloudflare
            ['Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)', '/about/', 403, 4, 403, 'AI Crawler'],
            ['Mozilla/5.0 AppleWebKit/537.36; compatible; ChatGPT-User/1.0', '/plants/', 200, 7, 200, 'AI Assistant'],
            ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', '/panel/login', 200, 3, 200, 'Search Engine Crawler'],
            ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', '/about/', 200, 9, 200, 'Search Engine Crawler'],
            // an impostor: a vulnerability scan calling itself Googlebot, not verified by Cloudflare
            ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', '/.env', 403, 6, 403, ''],
            ['Mozilla/5.0 (compatible; SomethingElse/1.0)', '/about/', 200, 100, 200, ''],
        ];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function report(): CrawlerTrafficReport
    {
        $client = new CloudflareClient(
            CloudflareSettings::fromConfig(['zoneId' => 'zone1', 'apiToken' => 'secret', 'hostname' => 'docs.example.org']),
            function (string $url, string $token, string $body): array {
                $this->queries[] = (string)(json_decode($body, true)['query'] ?? '');
                $groups = array_map(static fn (array $r): array => [
                    'count'      => $r[3],
                    'dimensions' => [
                        'userAgent'            => $r[0],
                        'clientRequestPath'    => $r[1],
                        'edgeResponseStatus'   => $r[2],
                        'originResponseStatus' => $r[4],
                        'verifiedBotCategory'  => $r[5],
                    ],
                ], $this->rows);
                return [200, ['data' => ['viewer' => ['zones' => [['httpRequestsAdaptiveGroups' => $groups]]]]]];
            }
        );
        $robots = "User-agent: *\nDisallow: /panel/\n\nUser-agent: GPTBot\nDisallow: /\n";
        return new CrawlerTrafficReport(
            $client,
            new CrawlerDayStore($this->dir),
            CrawlerPolicy::fromConfig([]),
            RobotsTxtMatcher::fromText($robots),
            'zone1',
            'docs.example.org'
        );
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function testASnapshotFetchesEachFinishedDayOnceNewestFirst(): void
    {
        $report = $this->report();

        self::assertSame(3, $report->snapshot(self::at('2026-12-04 09:00'), 3));
        self::assertCount(3, $this->queries);
        self::assertStringContainsString('datetime_geq: "2026-12-03T00:00:00Z"', $this->queries[0]);
        self::assertStringContainsString('datetime_lt: "2026-12-04T00:00:00Z"', $this->queries[0]);
        self::assertStringContainsString('zoneTag: "zone1"', $this->queries[0]);
        self::assertStringContainsString('clientRequestHTTPHost: "docs.example.org"', $this->queries[0]);
        self::assertStringContainsString('requestSource: "eyeball"', $this->queries[0]);
        self::assertStringContainsString('userAgent_like: "%GPTBot%"', $this->queries[0]);
        self::assertStringContainsString('userAgent_like: "%gptbot%"', $this->queries[0]);

        // the same three days are already stored; the next two older ones are fetched
        self::assertSame(2, $report->snapshot(self::at('2026-12-04 10:00'), 2));
        self::assertStringContainsString('datetime_geq: "2026-11-30T00:00:00Z"', $this->queries[3]);
    }

    public function testASnapshotNeverGoesBeyondCloudflaresHistory(): void
    {
        self::assertSame(CrawlerTrafficReport::HISTORY_DAYS, $this->report()->snapshot(self::at('2026-12-04 09:00'), 100));
    }

    public function testTheMonthCountsRequestsByBotAndAudience(): void
    {
        $report = $this->report();
        $report->snapshot(self::at('2026-12-03 09:00'), 2);

        $month = $report->forMonth(2026, 12, self::at('2027-01-10 09:00'));

        self::assertSame('2026-12', $month->getMonth());
        self::assertSame(2, $month->getDaysCovered());
        self::assertSame(31, $month->getDaysInMonth());

        $bots = $month->getBots();
        self::assertSame(['GPTBot', 'Bingbot', 'ChatGPT-User', 'Googlebot'], array_keys($bots));
        self::assertSame(
            ['audience' => 'ai-training', 'requests' => 102, 'blockedByCloudflare' => 10, 'refusedByServer' => 8,
                'againstRobots' => 80, 'unverified' => 0],
            $bots['GPTBot']
        );
        self::assertSame(
            ['audience' => 'everyone', 'requests' => 24, 'blockedByCloudflare' => 0, 'refusedByServer' => 0,
                'againstRobots' => 6, 'unverified' => 0],
            $bots['Bingbot']
        );
        // the impostor counts only as unverified, never as Googlebot's requests
        self::assertSame(0, $bots['Googlebot']['requests']);
        self::assertSame(12, $bots['Googlebot']['unverified']);
        self::assertSame(12, $month->getAudiences()['everyone']['unverified']);

        $audiences = $month->getAudiences();
        self::assertSame(102, $audiences['ai-training']['requests']);
        self::assertSame(8, $audiences['ai-training']['refusedByServer']);
        self::assertSame(14, $audiences['ai-answering']['requests']);
        self::assertSame(0, $audiences['scrapers']['requests']);
    }

    public function testFetchesAgainstRobotsTxtAreListedByPage(): void
    {
        $report = $this->report();
        $report->snapshot(self::at('2026-12-02 09:00'), 1);

        $month = $report->forMonth(2026, 12);

        // refused requests weren't served, so only GPTBot's 40 and bingbot's 3 count
        self::assertSame(['/plants/' => 40, '/panel/login' => 3], $month->getPagesAgainstRobots());
        self::assertSame(['/plants/' => 47, '/about/' => 9, '/panel/login' => 3, '/robots.txt' => 2], $month->getTopPages());
    }

    public function testCountsCrawlsByAiCompany(): void
    {
        $report = $this->report();
        $report->snapshot(self::at('2026-12-02 09:00'), 1);

        $companies = $report->forMonth(2026, 12)->getCompanyCrawls();

        self::assertSame(58, $companies['OpenAI']);
        self::assertSame(0, $companies['Anthropic']);
    }

    public function testTheCurrentMonthCountsOnlyFinishedDays(): void
    {
        self::assertSame(2, $this->report()->forMonth(2026, 12, self::at('2026-12-03 09:00'))->getDaysInMonth());
    }

    public function testAMonthWithNoSnapshotsIsEmpty(): void
    {
        $month = $this->report()->forMonth(2026, 9);

        self::assertSame(0, $month->getDaysCovered());
        self::assertSame([], $month->getBots());
    }

    public function testADayThatHitTheRowLimitIsMarkedIncomplete(): void
    {
        $this->rows = array_fill(0, CrawlerTrafficReport::ROW_LIMIT, $this->rows[0]);
        $report = $this->report();
        $report->snapshot(self::at('2026-12-02 09:00'), 1);

        self::assertSame(['2026-12-01'], $report->forMonth(2026, 12)->getIncompleteDays());
    }
}
