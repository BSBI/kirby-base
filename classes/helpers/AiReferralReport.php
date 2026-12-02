<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use BSBI\WebBase\models\AiReferralMonth;
use DateTimeImmutable;
use Kirby\Cms\App;

/**
 * Builds one month's figures for visits arriving from AI tools, from Fathom.
 *
 * Two independent measures are kept side by side, so a change in either one
 * can be spotted rather than silently shifting the trend:
 * - Fathom's own AI classification (the `ai_source` grouping);
 * - a fixed list of AI tool domains (DEFAULT_AI_DOMAINS), matched against the
 *   referring hostname.
 *
 * Search engine visits are included for comparison, along with ChatGPT's
 * utm_source tag and the pages AI visitors land on. Five API requests per
 * month. See documentation/fathom.md for the process and the caveats.
 */
final readonly class AiReferralReport
{
    /**
     * The AI tool domains tracked. Changing this list changes the trend: add
     * to it only with a dated note in documentation/fathom.md.
     *
     * @var list<string>
     */
    public const array DEFAULT_AI_DOMAINS = [
        'chatgpt.com',
        'chat.openai.com',
        'perplexity.ai',
        'claude.ai',
        'gemini.google.com',
        'copilot.microsoft.com',
        'chat.mistral.ai',
        'you.com',
        'meta.ai',
    ];

    /**
     * Search engines, for comparison: name => domain ('*' = any top-level domain).
     *
     * @var array<string, string>
     */
    public const array DEFAULT_SEARCH_ENGINES = [
        'google'     => 'google.*',
        'bing'       => 'bing.com',
        'duckduckgo' => 'duckduckgo.com',
    ];

    private const int LANDING_PAGES = 10;

    /**
     * @param FathomClient $client the site's Fathom API client
     * @param list<string> $aiDomains the AI tool domains to track
     * @param array<string, string> $searchEngines search engines to compare with
     */
    public function __construct(
        private FathomClient $client,
        private array $aiDomains = self::DEFAULT_AI_DOMAINS,
        private array $searchEngines = self::DEFAULT_SEARCH_ENGINES,
    ) {
    }

    /**
     * The report for a site, using its 'fathom' config option.
     *
     * @param App $kirby
     * @return self
     * @throws \InvalidArgumentException if the 'fathom' option holds non-text values
     */
    public static function forSite(App $kirby): self
    {
        return new self(new FathomClient(FathomSettings::fromConfig($kirby->option('fathom'))));
    }

    /**
     * The figures for one calendar month, in the site's timezone.
     *
     * @param int $year
     * @param int $month 1–12
     * @return AiReferralMonth
     * @throws FathomApiException if the API can't be called or answers with an error
     */
    public function forMonth(int $year, int $month): AiReferralMonth
    {
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month));
        $range = [
            'date_from' => $start->format('Y-m-d H:i:s'),
            'date_to'   => $start->modify('last day of this month')->format('Y-m-d 23:59:59'),
        ];

        $total = $this->client->aggregate(['aggregates' => 'visits'] + $range);

        $aiSources = [];
        foreach ($this->grouped('ai_source', $range) as $row) {
            $source = $row['ai_source'] ?? null;
            if (is_string($source) && trim($source) !== '') {
                $aiSources[trim($source)] = ($aiSources[trim($source)] ?? 0) + self::visits($row);
            }
        }
        arsort($aiSources);

        $aiDomainVisits = array_fill_keys($this->aiDomains, 0);
        $searchVisits = array_fill_keys(array_keys($this->searchEngines), 0);
        foreach ($this->grouped('referrer_hostname', $range) as $row) {
            $host = self::host($row['referrer_hostname'] ?? null);
            $aiDomain = $this->aiDomainFor($host);
            if ($aiDomain !== null) {
                $aiDomainVisits[$aiDomain] += self::visits($row);
                continue;
            }
            foreach ($this->searchEngines as $name => $domain) {
                if (self::hostMatches($host, $domain)) {
                    $searchVisits[$name] += self::visits($row);
                    break;
                }
            }
        }

        $chatGptTagged = $this->client->aggregate([
            'aggregates' => 'visits',
            'filters'    => [['property' => 'utm_source', 'operator' => 'is', 'value' => 'chatgpt.com']],
        ] + $range);

        $landingPages = [];
        foreach ($this->grouped('referrer_hostname,pathname', $range) as $row) {
            $path = $row['pathname'] ?? null;
            if (is_string($path) && $this->aiDomainFor(self::host($row['referrer_hostname'] ?? null)) !== null) {
                $landingPages[$path] = ($landingPages[$path] ?? 0) + self::visits($row);
            }
        }
        uksort($landingPages, static fn (string $a, string $b): int =>
            [$landingPages[$b], $a] <=> [$landingPages[$a], $b]);

        return new AiReferralMonth(
            $start->format('Y-m'),
            self::visits($total[0] ?? []),
            $aiSources,
            $aiDomainVisits,
            $searchVisits,
            self::visits($chatGptTagged[0] ?? []),
            array_slice($landingPages, 0, self::LANDING_PAGES, true),
        );
    }

    /**
     * Visits grouped by one or more fields, most first.
     *
     * @param string $grouping
     * @param array<string, string> $range
     * @return list<array<string, mixed>>
     * @throws FathomApiException
     */
    private function grouped(string $grouping, array $range): array
    {
        return $this->client->aggregate([
            'aggregates'     => 'visits',
            'field_grouping' => $grouping,
            'sort_by'        => 'visits:desc',
            'limit'          => 1000,
        ] + $range);
    }

    /**
     * The tracked AI domain a hostname belongs to, if any.
     *
     * @param string $host
     * @return string|null
     */
    private function aiDomainFor(string $host): ?string
    {
        foreach ($this->aiDomains as $domain) {
            if (self::hostMatches($host, $domain)) {
                return $domain;
            }
        }
        return null;
    }

    /**
     * Whether a hostname is a domain or one of its subdomains. '*' in the
     * domain stands for any top-level domain, e.g. 'google.*' matches google.co.uk.
     *
     * @param string $host
     * @param string $domain
     * @return bool
     */
    private static function hostMatches(string $host, string $domain): bool
    {
        if ($host === '') {
            return false;
        }
        $pattern = str_replace('\*', '[a-z]{2,3}(\.[a-z]{2})?', preg_quote(strtolower($domain), '/'));
        return preg_match('/(^|\.)' . $pattern . '$/', $host) === 1;
    }

    /**
     * A referrer hostname as Fathom gives it, reduced to a bare lowercase host.
     *
     * @param mixed $value e.g. 'https://www.perplexity.ai'
     * @return string e.g. 'perplexity.ai' ('' for none)
     */
    private static function host(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '';
        }
        $value = strtolower(trim($value));
        $host = parse_url(str_contains($value, '://') ? $value : 'https://' . $value, PHP_URL_HOST);
        return is_string($host) ? (string)preg_replace('/^www\./', '', $host) : '';
    }

    /**
     * The visits figure from a row (Fathom returns numbers as strings).
     *
     * @param array<string, mixed> $row
     * @return int
     */
    private static function visits(array $row): int
    {
        $visits = $row['visits'] ?? 0;
        return is_numeric($visits) ? (int)$visits : 0;
    }
}
