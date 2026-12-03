<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use DateTimeImmutable;

/**
 * One Fathom event's completions and value for a month, for the Stats area's
 * Outcomes card (bsbi-web #1022). One API request per event and month; the
 * dashboard keeps finished months for good, as it does the AI figures.
 *
 * Fathom reports `conversions` (completions), `unique_conversions` and
 * `value`, the total of the events' values in the site's currency's smallest
 * unit (pence). A month with no events comes back empty and counts as zero.
 */
final readonly class EventReport
{
    /**
     * @param FathomClient $client the site's Fathom API client
     */
    public function __construct(private FathomClient $client)
    {
    }

    /**
     * @param string $name the event name, e.g. 'Shop purchase'
     * @param DateTimeImmutable $monthStart the month's first day
     * @param DateTimeImmutable $now the month in progress runs to now
     * @return array{name: string, completions: int, value: int} value in pence
     * @throws FathomApiException if the API can't be called or answers with an error
     */
    public function forMonth(string $name, DateTimeImmutable $monthStart, DateTimeImmutable $now): array
    {
        $start = $monthStart->modify('first day of this month')->setTime(0, 0);
        $end = $start->modify('last day of this month')->setTime(23, 59, 59);
        if ($end > $now) {
            $end = $now;
        }

        $rows = $this->client->aggregateEvent($name, [
            'aggregates' => 'conversions,unique_conversions,value',
            'date_from'  => $start->format('Y-m-d H:i:s'),
            'date_to'    => $end->format('Y-m-d H:i:s'),
        ]);
        return [
            'name'        => $name,
            'completions' => self::number($rows[0]['conversions'] ?? 0),
            'value'       => self::number($rows[0]['value'] ?? 0),
        ];
    }

    /**
     * @param mixed $value a figure as Fathom returns it (often a string)
     * @return int
     */
    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int)round((float)$value) : 0;
    }
}
