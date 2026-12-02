<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\FathomClient;
use BSBI\WebBase\helpers\FathomSettings;
use BSBI\WebBase\helpers\SiteStatsReport;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SiteStatsReport: visitors and page views for today, this month
 * and this year, from Fathom.
 */
final class SiteStatsReportTest extends TestCase
{
    public function testReportsTodayThisMonthAndThisYearToNow(): void
    {
        $queries = [];
        $client = new FathomClient(
            FathomSettings::fromConfig(['apiToken' => 'secret', 'siteId' => 'ABCDEF']),
            static function (string $url, string $token) use (&$queries): array {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                $queries[] = $query;
                $visitors = match (substr((string)$query['date_from'], 0, 10)) {
                    '2026-12-02' => '40',
                    '2026-12-01' => '75',
                    default      => '9000',
                };
                return [200, [['uniques' => $visitors, 'pageviews' => (string)((int)$visitors * 3)]]];
            }
        );

        $periods = (new SiteStatsReport($client))->periods(new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame(['Today', 'This month', 'This year'], array_map(
            static fn ($p): string => $p->getLabel(),
            $periods
        ));
        self::assertSame([40, 75, 9000], array_map(static fn ($p): int => $p->getVisitors(), $periods));
        self::assertSame([120, 225, 27000], array_map(static fn ($p): int => $p->getPageviews(), $periods));
        self::assertSame(
            ['2026-12-02 00:00:00', '2026-12-01 00:00:00', '2026-01-01 00:00:00'],
            array_column($queries, 'date_from')
        );
        self::assertSame(['2026-12-02 14:30:00'], array_values(array_unique(array_column($queries, 'date_to'))));
        self::assertSame('uniques,pageviews', $queries[0]['aggregates']);
        self::assertSame('2026-12-01', $periods[1]->getFrom());
    }

    public function testAPeriodWithNoDataCountsAsZero(): void
    {
        $client = new FathomClient(
            FathomSettings::fromConfig(['apiToken' => 'secret', 'siteId' => 'ABCDEF']),
            static fn (string $url, string $token): array => [200, []]
        );

        $periods = (new SiteStatsReport($client))->periods(new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame(0, $periods[0]->getVisitors());
        self::assertSame(0, $periods[0]->getPageviews());
    }
}
