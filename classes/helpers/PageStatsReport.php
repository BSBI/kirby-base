<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use DateTimeImmutable;

/**
 * One page's visitors and page views from Fathom, for its Stats tab: today and
 * this month, and this year's page views. A year's unique visitors can't be
 * added up from shorter periods, and Fathom would need another request for
 * them, so the year has page views only.
 *
 * Three API requests, each filtered to the page's address (and to the site's
 * hostname when `fathom.hostname` is set). Dates are in the site's Fathom
 * timezone, as in SiteStatsReport.
 */
final readonly class PageStatsReport
{
    /**
     * @param FathomClient $client the site's Fathom API client
     * @param string $hostname the hostname to count visits to ('' for any)
     */
    public function __construct(private FathomClient $client, private string $hostname = '')
    {
    }

    /**
     * The three periods for one address, each from its start up to now.
     *
     * @param string $path the page's address path, e.g. /plants/bluebells
     * @param DateTimeImmutable $now
     * @return list<array{label: string, from: string, visitors: int|null, pageviews: int}>
     * @throws FathomApiException if the API can't be called or answers with an error
     */
    public function periods(string $path, DateTimeImmutable $now): array
    {
        $periods = [
            ['Today', $now->setTime(0, 0), true],
            ['This month', $now->modify('first day of this month')->setTime(0, 0), true],
            ['This year', $now->setDate((int)$now->format('Y'), 1, 1)->setTime(0, 0), false],
        ];

        $filters = [['property' => 'pathname', 'operator' => 'is', 'value' => $path]];
        if ($this->hostname !== '') {
            $filters[] = ['property' => 'hostname', 'operator' => 'is', 'value' => $this->hostname];
        }

        $result = [];
        foreach ($periods as [$label, $start, $withVisitors]) {
            $rows = $this->client->aggregate([
                'aggregates' => $withVisitors ? 'uniques,pageviews' : 'pageviews',
                'date_from'  => $start->format('Y-m-d H:i:s'),
                'date_to'    => $now->format('Y-m-d H:i:s'),
                'filters'    => $filters,
            ]);
            $result[] = [
                'label'     => $label,
                'from'      => $start->format('Y-m-d'),
                'visitors'  => $withVisitors ? self::number($rows[0]['uniques'] ?? 0) : null,
                'pageviews' => self::number($rows[0]['pageviews'] ?? 0),
            ];
        }
        return $result;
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
