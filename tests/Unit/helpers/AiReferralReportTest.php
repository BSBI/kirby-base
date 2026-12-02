<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\AiReferralReport;
use BSBI\WebBase\helpers\FathomClient;
use BSBI\WebBase\helpers\FathomSettings;
use BSBI\WebBase\models\AiReferralMonth;
use PHPUnit\Framework\TestCase;

/**
 * Tests for AiReferralReport: one month's visits arriving from AI tools,
 * built from canned Fathom API responses so the definitions are pinned.
 */
final class AiReferralReportTest extends TestCase
{
    /** @var list<array<string, string>> every query the fake API received */
    private array $queries = [];

    /**
     * A report over a fake Fathom API that answers by the query's grouping.
     */
    private function report(): AiReferralReport
    {
        $this->queries = [];
        $client = new FathomClient(
            FathomSettings::fromConfig(['apiToken' => 'secret', 'siteId' => 'ABCDEF']),
            function (string $url, string $token): array {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                /** @var array<string, string> $query */
                $this->queries[] = $query;
                return [200, $this->answer($query)];
            }
        );
        return new AiReferralReport($client);
    }

    /**
     * @param array<string, string> $query
     * @return list<array<string, string|null>>
     */
    private function answer(array $query): array
    {
        if (isset($query['filters'])) {
            return [['visits' => '4']];
        }
        return match ($query['field_grouping'] ?? '') {
            ''                  => [['visits' => '1000']],
            'ai_source'         => [
                ['visits' => '9', 'ai_source' => 'ChatGPT'],
                ['visits' => '3', 'ai_source' => 'Perplexity'],
                ['visits' => '900', 'ai_source' => null],
            ],
            'referrer_hostname' => [
                ['visits' => '500', 'referrer_hostname' => 'https://www.google.com'],
                ['visits' => '40', 'referrer_hostname' => 'https://www.google.co.uk'],
                ['visits' => '8', 'referrer_hostname' => 'https://chatgpt.com'],
                ['visits' => '2', 'referrer_hostname' => 'https://www.perplexity.ai'],
                ['visits' => '1', 'referrer_hostname' => 'https://gemini.google.com'],
                ['visits' => '30', 'referrer_hostname' => 'https://bing.com'],
                ['visits' => '7', 'referrer_hostname' => 'https://database.bsbi.org'],
            ],
            'referrer_hostname,pathname' => [
                ['visits' => '5', 'referrer_hostname' => 'https://chatgpt.com', 'pathname' => '/ddb'],
                ['visits' => '3', 'referrer_hostname' => 'https://chatgpt.com', 'pathname' => '/guidance'],
                ['visits' => '2', 'referrer_hostname' => 'https://www.perplexity.ai', 'pathname' => '/guidance'],
                ['visits' => '99', 'referrer_hostname' => 'https://www.google.com', 'pathname' => '/'],
            ],
            default => [],
        };
    }

    private function november(): AiReferralMonth
    {
        return $this->report()->forMonth(2026, 11);
    }

    public function testCoversTheWholeCalendarMonth(): void
    {
        $this->november();

        foreach ($this->queries as $query) {
            self::assertSame('2026-11-01 00:00:00', $query['date_from']);
            self::assertSame('2026-11-30 23:59:59', $query['date_to']);
        }
        self::assertCount(5, $this->queries);
    }

    public function testReadsTotalVisitsAndFathomsOwnAiClassification(): void
    {
        $month = $this->november();

        self::assertSame('2026-11', $month->getMonth());
        self::assertSame(1000, $month->getTotalVisits());
        self::assertSame(['ChatGPT' => 9, 'Perplexity' => 3], $month->getAiSourceVisits());
        self::assertSame(12, $month->getAiVisitsByFathom());
    }

    public function testCountsEveryTrackedAiDomainIncludingThoseWithNoVisits(): void
    {
        $visits = $this->november()->getAiDomainVisits();

        self::assertSame(8, $visits['chatgpt.com']);
        self::assertSame(2, $visits['perplexity.ai']);
        self::assertSame(1, $visits['gemini.google.com']);
        self::assertSame(0, $visits['claude.ai']);
        self::assertSame(array_values(AiReferralReport::DEFAULT_AI_DOMAINS), array_keys($visits));
    }

    public function testSearchEnginesAreGroupedAndAiSubdomainsAreNotCountedAsSearch(): void
    {
        $month = $this->november();

        self::assertSame(['google' => 540, 'bing' => 30, 'duckduckgo' => 0], $month->getSearchVisits());
        self::assertSame(11, $month->getAiVisitsByDomain());
    }

    public function testReadsChatGptTaggedVisits(): void
    {
        $month = $this->november();

        self::assertSame(4, $month->getChatGptTaggedVisits());
        $filtered = array_values(array_filter($this->queries, static fn (array $q): bool => isset($q['filters'])));
        self::assertSame(
            '[{"property":"utm_source","operator":"is","value":"chatgpt.com"}]',
            $filtered[0]['filters']
        );
    }

    public function testLandingPagesSumAcrossAiDomainsAndIgnoreOtherReferrers(): void
    {
        // Ties are broken by path, so the order is stable from run to run
        self::assertSame(['/ddb' => 5, '/guidance' => 5], $this->november()->getAiLandingPages());
    }

    public function testAiShareIsDomainVisitsOverTotalVisits(): void
    {
        self::assertEqualsWithDelta(1.1, $this->november()->getAiSharePercent(), 0.001);
    }

    public function testFebruaryEndsOnItsLastDay(): void
    {
        $this->report()->forMonth(2028, 2);

        self::assertSame('2028-02-29 23:59:59', $this->queries[0]['date_to']);
    }
}
