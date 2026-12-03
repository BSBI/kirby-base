<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\AiReferralReport;
use BSBI\WebBase\helpers\CloudflareClient;
use BSBI\WebBase\helpers\CloudflareSettings;
use BSBI\WebBase\helpers\CrawlerDayStore;
use BSBI\WebBase\helpers\CrawlerTrafficReport;
use BSBI\WebBase\helpers\RobotsTxtMatcher;
use BSBI\WebBase\helpers\CrawlerPolicy;
use BSBI\WebBase\helpers\FathomClient;
use BSBI\WebBase\helpers\FathomSettings;
use BSBI\WebBase\helpers\SiteStatsReport;
use BSBI\WebBase\helpers\StatsDashboard;
use DateTimeImmutable;
use Kirby\Cache\MemoryCache;
use PHPUnit\Framework\TestCase;

/**
 * Tests for StatsDashboard: the data behind the Panel's Stats view, and how it
 * is cached so the Panel doesn't call Fathom on every visit.
 */
final class StatsDashboardTest extends TestCase
{
    private const string NOW = '2026-12-02 14:30:00';

    private int $requests = 0;

    private bool $failing = false;

    private MemoryCache $cache;

    private int $cloudflareRequests = 0;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->requests = 0;
        $this->failing = false;
        $this->cache = new MemoryCache([]);
        $this->cloudflareRequests = 0;
        $this->dir = sys_get_temp_dir() . '/kb-stats-' . bin2hex(random_bytes(4));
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

    private function crawlerTraffic(): CrawlerTrafficReport
    {
        $client = new CloudflareClient(
            CloudflareSettings::fromConfig(['zoneId' => 'zone1', 'apiToken' => 't']),
            function (string $url, string $token, string $body): array {
                $this->cloudflareRequests++;
                return [200, ['data' => ['viewer' => ['zones' => [['httpRequestsAdaptiveGroups' => [
                    ['count' => 50, 'dimensions' => [
                        'userAgent' => 'GPTBot/1.2', 'clientRequestPath' => '/a/', 'edgeResponseStatus' => 200,
                        'originResponseStatus' => 200, 'verifiedBotCategory' => 'AI Crawler',
                    ]],
                ]]]]]]];
            }
        );
        return new CrawlerTrafficReport(
            $client,
            new CrawlerDayStore($this->dir),
            CrawlerPolicy::fromConfig([]),
            RobotsTxtMatcher::fromText("User-agent: GPTBot\nDisallow: /\n"),
            'zone1',
            'docs.example.org'
        );
    }

    /**
     * @param array<string, mixed> $fathom the 'fathom' option
     * @param array<string, mixed> $crawlers the 'crawlers' option
     */
    private function dashboard(
        array $fathom = ['apiToken' => 'secret', 'siteId' => 'ABCDEF'],
        array $crawlers = ['audiences' => ['ai-answering' => 'open', 'ai-training' => 'undecided']],
        ?CrawlerTrafficReport $crawlerTraffic = null
    ): StatsDashboard {
        $settings = FathomSettings::fromConfig($fathom);
        $client = new FathomClient($settings, function (string $url, string $token): array {
            $this->requests++;
            if ($this->failing) {
                return [500, ['error' => 'Server error']];
            }
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            return [200, match ($query['field_grouping'] ?? '') {
                ''                  => [['uniques' => '10', 'pageviews' => '30', 'visits' => '10']],
                'referrer_hostname' => [['visits' => '2', 'referrer_hostname' => 'https://chatgpt.com']],
                default             => [],
            }];
        });
        return new StatsDashboard(
            $settings,
            new SiteStatsReport($client),
            new AiReferralReport($client),
            $this->cache,
            CrawlerPolicy::fromConfig($crawlers),
            $crawlerTraffic,
            'Cloudflare needs setting up.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function props(?StatsDashboard $dashboard = null, bool $refresh = false): array
    {
        return ($dashboard ?? $this->dashboard())->props(new DateTimeImmutable(self::NOW), $refresh);
    }

    public function testWithoutApiAccessItSaysSoAndCallsNothing(): void
    {
        $props = $this->props($this->dashboard(['siteId' => 'ABCDEF']));

        self::assertFalse($props['configured']);
        self::assertStringContainsString('fathom.php', $props['notice']);
        self::assertSame([], $props['periods']);
        self::assertSame([], $props['aiMonths']);
        self::assertSame(0, $this->requests);
    }

    public function testShowsThePeriodsAndTheLastThreeMonthsPlusThisOneNewestFirst(): void
    {
        $props = $this->props();

        self::assertTrue($props['configured']);
        self::assertSame('', $props['notice']);
        self::assertSame('Today', $props['periods'][0]['label']);
        self::assertSame(10, $props['periods'][0]['visitors']);
        self::assertSame(30, $props['periods'][0]['pageviews']);
        self::assertSame(
            ['2026-12', '2026-11', '2026-10', '2026-09'],
            array_column($props['aiMonths'], 'month')
        );
        self::assertTrue($props['aiMonths'][0]['partial']);
        self::assertFalse($props['aiMonths'][1]['partial']);
        self::assertSame(2, $props['aiMonths'][1]['aiVisitsByDomain']);
        self::assertSame(20.0, $props['aiMonths'][1]['aiSharePercent']);
    }

    public function testASecondViewIsServedFromTheCache(): void
    {
        $this->props();
        $first = $this->requests;
        self::assertSame(3 + 4 * 5, $first);

        $this->props();

        self::assertSame($first, $this->requests);
    }

    public function testRefreshFetchesTheCurrentFiguresButNotFinishedMonths(): void
    {
        $this->props();
        $this->requests = 0;

        $this->props(refresh: true);

        // today/month/year, and the current month's five requests; past months stay cached
        self::assertSame(3 + 5, $this->requests);
    }

    public function testAnApiErrorIsShownAndNothingIsCached(): void
    {
        $this->failing = true;

        $props = $this->props();

        self::assertTrue($props['configured']);
        self::assertStringContainsString('HTTP 500', $props['notice']);
        self::assertSame([], $props['periods']);

        $this->failing = false;
        self::assertNotSame([], $this->props()['periods']);
    }

    public function testListsTheCrawlerPolicyWhetherOrNotFathomIsConfigured(): void
    {
        $audiences = $this->props($this->dashboard(['siteId' => 'ABCDEF']))['crawlerAudiences'];

        $byKey = array_column($audiences, null, 'key');
        self::assertSame('AI answering a question', $byKey['ai-answering']['label']);
        self::assertSame('Allowed', $byKey['ai-answering']['decision']);
        self::assertSame('To decide (treated as not allowed)', $byKey['ai-training']['decision']);
        self::assertFalse($byKey['ai-training']['open']);
        self::assertGreaterThan(0, $byKey['ai-training']['bots']);
    }

    public function testPassesTheFathomDashboardLinkEvenWithoutAToken(): void
    {
        $url = 'https://app.usefathom.com/share/abc/docs';

        self::assertSame($url, $this->props($this->dashboard(['siteId' => 'ABCDEF', 'dashboardUrl' => $url]))['fathomUrl']);
        self::assertSame('', $this->props()['fathomUrl']);
    }

    public function testWithoutCloudflareTheCrawlerFiguresSaySo(): void
    {
        $cloudflare = $this->props()['cloudflare'];

        self::assertFalse($cloudflare['configured']);
        self::assertSame('Cloudflare needs setting up.', $cloudflare['notice']);
        self::assertSame([], $cloudflare['months']);
    }

    public function testShowsCrawlerMonthsWithCrawlsAgainstClickThroughs(): void
    {
        $props = $this->props($this->dashboard(crawlerTraffic: $this->crawlerTraffic()));
        $cloudflare = $props['cloudflare'];

        self::assertTrue($cloudflare['configured']);
        self::assertSame(StatsDashboard::SNAPSHOT_DAYS_PER_VIEW, $this->cloudflareRequests);
        self::assertSame(['2026-12', '2026-11', '2026-10', '2026-09'], array_column($cloudflare['months'], 'month'));

        $november = $cloudflare['months'][1];
        self::assertSame(4, $november['daysCovered']);
        self::assertSame(200, $november['audiences']['ai-training']['againstRobots']);
        $openAi = array_column($november['companies'], null, 'name')['OpenAI'];
        // GPTBot's 200 requests against the 2 visits the fake Fathom reports from chatgpt.com
        self::assertSame(['name' => 'OpenAI', 'crawls' => 200, 'visits' => 2], $openAi);
    }

    public function testCloudflareIsAskedAtMostOnceAnHourUnlessRefreshed(): void
    {
        $dashboard = $this->dashboard(crawlerTraffic: $this->crawlerTraffic());
        $this->props($dashboard);
        $this->cloudflareRequests = 0;

        $this->props($dashboard);
        self::assertSame(0, $this->cloudflareRequests);

        $this->props($dashboard, refresh: true);
        self::assertSame(StatsDashboard::SNAPSHOT_DAYS_PER_VIEW, $this->cloudflareRequests);
    }
}
