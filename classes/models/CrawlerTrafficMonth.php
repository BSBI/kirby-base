<?php

declare(strict_types=1);

namespace BSBI\WebBase\models;

/**
 * One month of crawler requests, from Cloudflare's daily snapshots. Built by
 * CrawlerTrafficReport; see documentation/cloudflare.md for what each figure
 * means and what it can't see.
 *
 * "Requests" counts every request from a known crawler; "blocked by
 * Cloudflare" those Cloudflare refused (403) without asking the server;
 * "refused by the server" those the server itself refused (403), such as the
 * hosting company's firewall; "against robots.txt" those that were served
 * although robots.txt asks that crawler not to fetch the page. All of these
 * count only requests Cloudflare verified as that crawler; "unverified"
 * counts the rest, which used a crawler's name (often scanners).
 */
final readonly class CrawlerTrafficMonth
{
    /**
     * @param string $month the month, as YYYY-MM
     * @param int $daysCovered days with a snapshot
     * @param int $daysInMonth days in the month (so far, for the current month)
     * @param list<string> $incompleteDays days cut short by Cloudflare's row limit
     * @param array<string, array{requests: int, blockedByCloudflare: int, refusedByServer: int,
     *     againstRobots: int, unverified: int}> $audiences by audience key
     * @param array<string, array{audience: string, requests: int, blockedByCloudflare: int, refusedByServer: int,
     *     againstRobots: int, unverified: int}> $bots
     *     by bot token, most requests first
     * @param array<string, int> $topPages most-fetched paths, most first
     * @param array<string, int> $pagesAgainstRobots paths most fetched against robots.txt, most first
     * @param array<string, int> $companyCrawls requests from each AI company's crawlers
     */
    public function __construct(
        private string $month,
        private int $daysCovered,
        private int $daysInMonth,
        private array $incompleteDays,
        private array $audiences,
        private array $bots,
        private array $topPages,
        private array $pagesAgainstRobots,
        private array $companyCrawls,
    ) {
    }

    /**
     * @return string the month, as YYYY-MM
     */
    public function getMonth(): string
    {
        return $this->month;
    }

    /**
     * @return int days with a snapshot
     */
    public function getDaysCovered(): int
    {
        return $this->daysCovered;
    }

    /**
     * @return int days in the month (so far, for the current month)
     */
    public function getDaysInMonth(): int
    {
        return $this->daysInMonth;
    }

    /**
     * @return list<string> days cut short by Cloudflare's row limit, as YYYY-MM-DD
     */
    public function getIncompleteDays(): array
    {
        return $this->incompleteDays;
    }

    /**
     * @return array<string, array{requests: int, blockedByCloudflare: int, refusedByServer: int,
     *     againstRobots: int, unverified: int}> by audience key, every audience
     */
    public function getAudiences(): array
    {
        return $this->audiences;
    }

    /**
     * @return array<string, array{audience: string, requests: int, blockedByCloudflare: int, refusedByServer: int,
     *     againstRobots: int, unverified: int}>
     *     by bot token, most requests first
     */
    public function getBots(): array
    {
        return $this->bots;
    }

    /**
     * @return array<string, int> the pages crawlers fetched most, most first
     */
    public function getTopPages(): array
    {
        return $this->topPages;
    }

    /**
     * @return array<string, int> the pages most fetched against robots.txt, most first
     */
    public function getPagesAgainstRobots(): array
    {
        return $this->pagesAgainstRobots;
    }

    /**
     * @return array<string, int> requests from each AI company's crawlers
     */
    public function getCompanyCrawls(): array
    {
        return $this->companyCrawls;
    }

    /**
     * The month as plain values, for caching and the Panel.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'month'              => $this->month,
            'daysCovered'        => $this->daysCovered,
            'daysInMonth'        => $this->daysInMonth,
            'incompleteDays'     => $this->incompleteDays,
            'audiences'          => $this->audiences,
            'bots'               => $this->bots,
            'topPages'           => $this->topPages,
            'pagesAgainstRobots' => $this->pagesAgainstRobots,
            'companyCrawls'      => $this->companyCrawls,
        ];
    }
}
