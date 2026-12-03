<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\PageStatsPanel;
use BSBI\WebBase\helpers\StatsPanel;
use BSBI\WebBase\Testing\KirbyTestEnvironment;
use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PageStatsPanel: what a page's Stats tab shows, and to whom
 * (bsbi-web #1021). The site has English and Welsh; Bluebells and Plants have
 * Welsh slugs, Quiet has no Welsh content.
 */
final class PageStatsPanelTest extends TestCase
{
    private const array FATHOM = [
        'siteId'       => 'ABCDEF',
        'apiToken'     => 'secret',
        'showPanel'    => true,
        'dashboardUrl' => 'https://app.usefathom.com/share/abcdef/site',
    ];

    private static App $kirby;

    /** @var list<string> the pathname each Fathom request was filtered to */
    private array $requested = [];

    public static function setUpBeforeClass(): void
    {
        self::$kirby = KirbyTestEnvironment::bootWithContent(
            dirname(__DIR__, 2) . '/fixtures/page-stats',
            'kirby-base-page-stats',
            [
                'urls'      => ['index' => 'https://example.org'],
                'options'   => [
                    'languages' => true,
                    'cache.' . StatsPanel::CACHE => ['type' => 'memory'],
                ],
                // Welsh first, as Kirby loads them on bsbi.org: the default must still come first
                'languages' => [
                    ['code' => 'cy', 'name' => 'Cymraeg', 'url' => '/cy'],
                    ['code' => 'en', 'name' => 'English', 'default' => true, 'url' => '/'],
                ],
                'roles' => [['name' => 'admin'], ['name' => 'editor'], ['name' => 'member']],
                'users' => [
                    ['email' => 'editor@example.org', 'role' => 'editor'],
                    ['email' => 'member@example.org', 'role' => 'member'],
                ],
            ]
        );
    }

    protected function setUp(): void
    {
        App::instance(self::$kirby);
        self::$kirby->cache(StatsPanel::CACHE)->flush();
        self::$kirby->impersonate('editor@example.org');
        $this->requested = [];
    }

    /**
     * @param array<string, mixed> $fathom the 'fathom' option
     * @param int $status the HTTP status Fathom answers with
     */
    private function panel(array $fathom = self::FATHOM, int $status = 200): PageStatsPanel
    {
        return new PageStatsPanel(
            self::$kirby,
            $fathom,
            function (string $url, string $token) use ($status): array {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                $filters = json_decode((string)$query['filters'], true);
                $this->requested[] = is_array($filters) ? (string)$filters[0]['value'] : '';
                return $status === 200
                    ? [200, [['uniques' => '3', 'pageviews' => '5']]]
                    : [$status, ['error' => 'Something went wrong']];
            }
        );
    }

    private static function page(string $id): Page
    {
        $page = self::$kirby->page($id);
        self::assertInstanceOf(Page::class, $page);
        return $page;
    }

    /**
     * @param array<string, mixed> $props
     * @return list<string>
     */
    private static function paths(array $props): array
    {
        $languages = $props['languages'];
        self::assertIsArray($languages);
        return array_values(array_map(static fn (array $l): string => $l['path'], $languages));
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-02 14:30:00');
    }

    public function testShowsEachLanguagesFiguresUnderItsOwnAddress(): void
    {
        $props = $this->panel()->props(self::page('plants/bluebells'), self::now(), false);

        self::assertSame('ready', $props['state']);
        self::assertSame(['/plants/bluebells', '/cy/planhigion/clychau-glas'], self::paths($props));
        self::assertSame(['English', 'Cymraeg'], array_column($props['languages'], 'name'));
        self::assertSame(
            ['label' => 'This month', 'from' => '2026-12-01', 'visitors' => 3, 'pageviews' => 5],
            $props['languages'][1]['periods'][1]
        );
        self::assertSame('https://app.usefathom.com/share/abcdef/site', $props['fathomUrl']);
        self::assertSame('2026-12-02 14:30', $props['updated']);
        self::assertSame(6, count($this->requested), 'three periods for each language');
    }

    public function testAPageWithoutWelshContentShowsEnglishOnly(): void
    {
        $props = $this->panel()->props(self::page('plants/quiet'), self::now(), false);

        self::assertSame(['/plants/quiet'], self::paths($props));
    }

    public function testTheHomePageIsTheSitesRootInEachLanguage(): void
    {
        $props = $this->panel()->props(self::page('home'), self::now(), false);

        self::assertSame(['/', '/cy'], self::paths($props));
    }

    public function testFiguresAreKeptSoReopeningTheTabAsksFathomNothing(): void
    {
        $this->panel()->props(self::page('plants/bluebells'), self::now(), false);
        $this->requested = [];

        $this->panel()->props(self::page('plants/bluebells'), self::now(), false);
        self::assertSame([], $this->requested);

        $this->panel()->props(self::page('plants/quiet'), self::now(), false);
        self::assertSame(['/plants/quiet', '/plants/quiet', '/plants/quiet'], $this->requested, 'each page is kept separately');
    }

    public function testRefreshAsksFathomAgain(): void
    {
        $this->panel()->props(self::page('plants/quiet'), self::now(), false);
        $this->requested = [];

        $this->panel()->props(self::page('plants/quiet'), self::now(), true);

        self::assertCount(3, $this->requested);
    }

    public function testOtherRolesAreToldWhoSeesItAndFathomIsNotAsked(): void
    {
        self::$kirby->impersonate('member@example.org');

        $props = $this->panel()->props(self::page('plants/bluebells'), self::now(), false);

        self::assertSame('not-allowed', $props['state']);
        self::assertSame([], $props['languages']);
        self::assertNotSame('', $props['message']);
        self::assertSame([], $this->requested);
    }

    public function testNothingIsShownWhenTheStatsAreaIsOff(): void
    {
        $props = $this->panel(['showPanel' => false] + self::FATHOM)->props(self::page('plants/bluebells'), self::now(), false);

        self::assertSame('off', $props['state']);
        self::assertSame([], $this->requested);
    }

    public function testWithoutAnApiTokenItSaysSo(): void
    {
        $props = $this->panel(['apiToken' => ''] + self::FATHOM)->props(self::page('plants/bluebells'), self::now(), false);

        self::assertSame('no-token', $props['state']);
        self::assertStringContainsString('token', $props['message']);
        self::assertSame([], $this->requested);
    }

    public function testAFathomErrorIsAMessageNotAnException(): void
    {
        $props = $this->panel(self::FATHOM, 429)->props(self::page('plants/bluebells'), self::now(), false);

        self::assertSame('error', $props['state']);
        self::assertStringContainsString('Fathom could not be reached', $props['message']);
        self::assertSame([], $props['languages']);
    }

    public function testAnErrorIsNotKeptSoTheNextOpeningTriesAgain(): void
    {
        $this->panel(self::FATHOM, 429)->props(self::page('plants/quiet'), self::now(), false);
        $this->requested = [];

        $props = $this->panel()->props(self::page('plants/quiet'), self::now(), false);

        self::assertSame('ready', $props['state']);
        self::assertCount(3, $this->requested);
    }
}
