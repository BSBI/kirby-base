<?php

declare(strict_types=1);

namespace BSBI\WebBase\models;

/**
 * One month of visits arriving from AI tools, as measured in Fathom.
 * Built by AiReferralReport; see documentation/fathom.md for what each
 * figure means and what it can't see.
 */
final readonly class AiReferralMonth
{
    /**
     * @param string $month the month, as YYYY-MM
     * @param int $totalVisits all visits to the site in the month
     * @param array<string, int> $aiSourceVisits visits by Fathom's own AI classification
     * @param array<string, int> $aiDomainVisits visits by tracked AI domain (0 for none)
     * @param array<string, int> $searchVisits visits by search engine, for comparison
     * @param int $chatGptTaggedVisits visits tagged utm_source=chatgpt.com
     * @param array<string, int> $aiLandingPages most-visited paths from tracked AI domains
     */
    public function __construct(
        private string $month,
        private int $totalVisits,
        private array $aiSourceVisits,
        private array $aiDomainVisits,
        private array $searchVisits,
        private int $chatGptTaggedVisits,
        private array $aiLandingPages,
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
     * @return int all visits to the site in the month
     */
    public function getTotalVisits(): int
    {
        return $this->totalVisits;
    }

    /**
     * Visits by Fathom's own AI classification (its `ai_source` grouping).
     *
     * @return array<string, int> by AI source name, most visits first
     */
    public function getAiSourceVisits(): array
    {
        return $this->aiSourceVisits;
    }

    /**
     * @return int total visits Fathom classifies as from AI tools
     */
    public function getAiVisitsByFathom(): int
    {
        return array_sum($this->aiSourceVisits);
    }

    /**
     * Visits from each tracked AI domain, including those with none.
     *
     * @return array<string, int> by domain, in the tracked list's order
     */
    public function getAiDomainVisits(): array
    {
        return $this->aiDomainVisits;
    }

    /**
     * @return int total visits from the tracked AI domains
     */
    public function getAiVisitsByDomain(): int
    {
        return array_sum($this->aiDomainVisits);
    }

    /**
     * Visits from search engines, for comparison with AI.
     *
     * @return array<string, int> by search engine
     */
    public function getSearchVisits(): array
    {
        return $this->searchVisits;
    }

    /**
     * @return int visits whose link was tagged utm_source=chatgpt.com
     */
    public function getChatGptTaggedVisits(): int
    {
        return $this->chatGptTaggedVisits;
    }

    /**
     * The pages most visited from the tracked AI domains.
     *
     * @return array<string, int> by path, most visits first
     */
    public function getAiLandingPages(): array
    {
        return $this->aiLandingPages;
    }

    /**
     * Visits from tracked AI domains as a share of all visits.
     *
     * @return float a percentage (0 when the site had no visits)
     */
    public function getAiSharePercent(): float
    {
        return $this->totalVisits > 0 ? $this->getAiVisitsByDomain() / $this->totalVisits * 100 : 0.0;
    }

    /**
     * The month as plain values, for caching and the Panel.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'month'               => $this->month,
            'totalVisits'         => $this->totalVisits,
            'aiVisitsByDomain'    => $this->getAiVisitsByDomain(),
            'aiSharePercent'      => round($this->getAiSharePercent(), 2),
            'aiVisitsByFathom'    => $this->getAiVisitsByFathom(),
            'chatGptTaggedVisits' => $this->chatGptTaggedVisits,
            'searchVisitsTotal'   => array_sum($this->searchVisits),
            'aiDomainVisits'      => $this->aiDomainVisits,
            'aiSourceVisits'      => $this->aiSourceVisits,
            'searchVisits'        => $this->searchVisits,
            'aiLandingPages'      => $this->aiLandingPages,
        ];
    }
}
