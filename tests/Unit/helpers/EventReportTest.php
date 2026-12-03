<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\EventReport;
use BSBI\WebBase\helpers\FathomApiException;
use BSBI\WebBase\helpers\FathomClient;
use BSBI\WebBase\helpers\FathomSettings;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Tests for EventReport: one Fathom event's completions and value for a month
 * (bsbi-web #1022), for the Stats area's Outcomes card.
 */
final class EventReportTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $queries = [];

    /**
     * @param array{0: int, 1: mixed} $answer
     */
    private function report(array $answer): EventReport
    {
        return new EventReport(new FathomClient(
            FathomSettings::fromConfig(['apiToken' => 'secret', 'siteId' => 'ABCDEF']),
            function (string $url, string $token) use ($answer): array {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                $this->queries[] = $query;
                return $answer;
            }
        ));
    }

    public function testAsksFathomForTheNamedEventInThatMonth(): void
    {
        $this->report([200, []])->forMonth('Shop purchase', new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame([
            'entity'      => 'event',
            'site_id'     => 'ABCDEF',
            'entity_name' => 'Shop purchase',
            'aggregates'  => 'conversions,unique_conversions,value',
            'date_from'   => '2026-11-01 00:00:00',
            'date_to'     => '2026-11-30 23:59:59',
        ], $this->queries[0]);
    }

    public function testTheMonthInProgressRunsToNow(): void
    {
        $this->report([200, []])->forMonth('Shop purchase', new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame('2026-12-02 14:30:00', $this->queries[0]['date_to']);
    }

    public function testReadsCompletionsAndValue(): void
    {
        $figures = $this->report([200, [['conversions' => '3', 'unique_conversions' => '2', 'value' => '4500']]])
            ->forMonth('Shop purchase', new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame(['name' => 'Shop purchase', 'completions' => 3, 'value' => 4500], $figures);
    }

    public function testAMonthWithNoEventsIsZero(): void
    {
        $figures = $this->report([200, []])
            ->forMonth('Event booking', new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-02 14:30:00'));

        self::assertSame(['name' => 'Event booking', 'completions' => 0, 'value' => 0], $figures);
    }

    public function testAFathomErrorIsPassedOn(): void
    {
        $this->expectException(FathomApiException::class);

        $this->report([400, ['error' => 'Unknown aggregate']])
            ->forMonth('Shop purchase', new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-02 14:30:00'));
    }

    public function testTheEventsComeFromConfigAsAListOfNames(): void
    {
        $settings = FathomSettings::fromConfig(['events' => ['Shop purchase', ' Event booking ', '', 42, 'Shop purchase']]);

        self::assertSame(['Shop purchase', 'Event booking'], $settings->events());
        self::assertSame([], FathomSettings::fromConfig([])->events());
    }
}
