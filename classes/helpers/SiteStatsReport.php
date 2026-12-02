<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use BSBI\WebBase\models\SiteStatsPeriod;
use DateTimeImmutable;

/**
 * Visitors and page views for today, this month and this year, from Fathom.
 * One API request per period. Dates are in the site's Fathom timezone.
 */
final readonly class SiteStatsReport
{
    /**
     * @param FathomClient $client the site's Fathom API client
     */
    public function __construct(private FathomClient $client)
    {
    }

    /**
     * The three periods, each from its start up to now.
     *
     * @param DateTimeImmutable $now
     * @return list<SiteStatsPeriod>
     * @throws FathomApiException if the API can't be called or answers with an error
     */
    public function periods(DateTimeImmutable $now): array
    {
        $starts = [
            'Today'      => $now->setTime(0, 0),
            'This month' => $now->modify('first day of this month')->setTime(0, 0),
            'This year'  => $now->setDate((int)$now->format('Y'), 1, 1)->setTime(0, 0),
        ];

        $periods = [];
        foreach ($starts as $label => $start) {
            $rows = $this->client->aggregate([
                'aggregates' => 'uniques,pageviews',
                'date_from'  => $start->format('Y-m-d H:i:s'),
                'date_to'    => $now->format('Y-m-d H:i:s'),
            ]);
            $periods[] = new SiteStatsPeriod(
                $label,
                $start->format('Y-m-d'),
                self::number($rows[0]['uniques'] ?? 0),
                self::number($rows[0]['pageviews'] ?? 0),
            );
        }
        return $periods;
    }

    /**
     * @param mixed $value a figure as Fathom returns it (often a string)
     * @return int
     */
    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int)$value : 0;
    }
}
