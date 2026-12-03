<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\FathomApiException;
use BSBI\WebBase\helpers\FathomClient;
use BSBI\WebBase\helpers\FathomSettings;
use BSBI\WebBase\helpers\PageStatsReport;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PageStatsReport: one page's visitors and page views from Fathom,
 * for the page's Stats tab (bsbi-web #1021).
 */
final class PageStatsReportTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $queries = [];

    /**
     * @param array<string, mixed> $config extra fathom config
     * @param \Closure(array<string, mixed>): array{0: int, 1: mixed}|null $answer
     */
    private function report(array $config = [], ?\Closure $answer = null): PageStatsReport
    {
        $answer ??= static function (array $query): array {
            $visitors = match (substr((string)$query['date_from'], 0, 10)) {
                '2026-12-02' => '4',
                '2026-12-01' => '30',
                default      => '900',
            };
            return [200, [['uniques' => $visitors, 'pageviews' => (string)((int)$visitors * 2)]]];
        };
        $settings = FathomSettings::fromConfig(['apiToken' => 'secret', 'siteId' => 'ABCDEF'] + $config);
        $client = new FathomClient(
            $settings,
            function (string $url, string $token) use ($answer): array {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                $this->queries[] = $query;
                return $answer($query);
            }
        );
        return new PageStatsReport($client, $settings->hostname());
    }

    public function testTodayAndThisMonthHaveVisitorsAndPageViewsTheYearPageViewsOnly(): void
    {
        $periods = $this->report()->periods('/plants/bluebells', new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame([
            ['label' => 'Today', 'from' => '2026-12-02', 'visitors' => 4, 'pageviews' => 8],
            ['label' => 'This month', 'from' => '2026-12-01', 'visitors' => 30, 'pageviews' => 60],
            // a year's unique visitors can't be added up, so it isn't asked for
            ['label' => 'This year', 'from' => '2026-01-01', 'visitors' => null, 'pageviews' => 1800],
        ], $periods);
        self::assertSame(['uniques,pageviews', 'uniques,pageviews', 'pageviews'], array_column($this->queries, 'aggregates'));
        self::assertSame(
            ['2026-12-02 00:00:00', '2026-12-01 00:00:00', '2026-01-01 00:00:00'],
            array_column($this->queries, 'date_from')
        );
        self::assertSame(['2026-12-02 14:30:00'], array_values(array_unique(array_column($this->queries, 'date_to'))));
    }

    public function testEachRequestIsFilteredToThePagesAddress(): void
    {
        $this->report()->periods('/cy/planhigion/clychau-glas', new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertCount(3, $this->queries);
        foreach ($this->queries as $query) {
            self::assertSame(
                [['property' => 'pathname', 'operator' => 'is', 'value' => '/cy/planhigion/clychau-glas']],
                json_decode((string)$query['filters'], true)
            );
        }
    }

    public function testAHostnameNarrowsItToThatSite(): void
    {
        $this->report(['hostname' => 'https://bsbi.org'])->periods('/', new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame(
            [
                ['property' => 'pathname', 'operator' => 'is', 'value' => '/'],
                ['property' => 'hostname', 'operator' => 'is', 'value' => 'https://bsbi.org'],
            ],
            json_decode((string)$this->queries[0]['filters'], true)
        );
    }

    public function testAPageNobodyVisitedCountsAsZero(): void
    {
        $periods = $this->report([], static fn (array $query): array => [200, []])
            ->periods('/quiet', new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame([0, 0, null], array_column($periods, 'visitors'));
        self::assertSame([0, 0, 0], array_column($periods, 'pageviews'));
    }

    public function testAFathomErrorIsPassedOn(): void
    {
        $this->expectException(FathomApiException::class);

        $this->report([], static fn (array $query): array => [429, ['error' => 'Too many requests']])
            ->periods('/plants', new DateTimeImmutable('2026-12-02 14:30:00'));
    }
}
