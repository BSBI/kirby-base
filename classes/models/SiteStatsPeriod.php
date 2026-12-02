<?php

declare(strict_types=1);

namespace BSBI\WebBase\models;

/**
 * Visitors and page views for one period up to now (today, this month, this
 * year), from Fathom. Built by SiteStatsReport.
 */
final readonly class SiteStatsPeriod
{
    /**
     * @param string $label e.g. 'This month'
     * @param string $from the period's first day, as YYYY-MM-DD
     * @param int $visitors unique visitors
     * @param int $pageviews page views
     */
    public function __construct(
        private string $label,
        private string $from,
        private int $visitors,
        private int $pageviews,
    ) {
    }

    /**
     * @return string e.g. 'This month'
     */
    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * @return string the period's first day, as YYYY-MM-DD
     */
    public function getFrom(): string
    {
        return $this->from;
    }

    /**
     * @return int unique visitors
     */
    public function getVisitors(): int
    {
        return $this->visitors;
    }

    /**
     * @return int page views
     */
    public function getPageviews(): int
    {
        return $this->pageviews;
    }

    /**
     * The period as plain values, for caching and the Panel.
     *
     * @return array{label: string, from: string, visitors: int, pageviews: int}
     */
    public function toArray(): array
    {
        return [
            'label'     => $this->label,
            'from'      => $this->from,
            'visitors'  => $this->visitors,
            'pageviews' => $this->pageviews,
        ];
    }
}
