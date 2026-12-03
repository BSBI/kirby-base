<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use Closure;
use Kirby\Http\Remote;

/**
 * Reads statistics from the Fathom Analytics API (https://usefathom.com/api).
 *
 * Only the aggregations endpoint is used. Each request counts towards the
 * account's monthly pageviews and its rate limit (600 an hour on the included
 * tier), so callers that run often (a Panel dashboard) should cache results.
 */
final readonly class FathomClient
{
    private const string BASE_URL = 'https://api.usefathom.com/v1';

    /** @var Closure(string, string): array{0: int, 1: mixed} */
    private Closure $transport;

    /**
     * @param FathomSettings $settings the site's Fathom settings
     * @param Closure(string, string): array{0: int, 1: mixed}|null $transport given a URL
     *        and the API token, returns [HTTP status code, decoded JSON body]. Defaults to
     *        a GET with Kirby's Remote; injectable for tests.
     */
    public function __construct(
        private FathomSettings $settings,
        ?Closure $transport = null
    ) {
        $this->transport = $transport ?? static function (string $url, string $token): array {
            $response = Remote::request($url, [
                'method'  => 'GET',
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                ],
            ]);
            return [$response->code() ?? 0, $response->json()];
        };
    }

    /**
     * Aggregated pageview statistics for the site.
     *
     * @param array<string, mixed> $query the aggregation parameters (aggregates,
     *        field_grouping, date_from, date_to, sort_by, limit, filters…); `filters`
     *        may be given as an array and is JSON-encoded
     * @return list<array<string, mixed>> one row per group
     * @throws FathomApiException if there is no API access, or the API answers with an error
     */
    public function aggregate(array $query): array
    {
        return $this->request(['entity' => 'pageview', 'entity_id' => $this->settings->siteId()], $query);
    }

    /**
     * Aggregated figures for one of the site's events, by its name.
     *
     * @param string $name the event name, e.g. 'Shop purchase'
     * @param array<string, mixed> $query the aggregation parameters (aggregates, date_from, date_to…)
     * @return list<array<string, mixed>> one row per group
     * @throws FathomApiException if there is no API access, or the API answers with an error
     */
    public function aggregateEvent(string $name, array $query): array
    {
        return $this->request(
            ['entity' => 'event', 'site_id' => $this->settings->siteId(), 'entity_name' => $name],
            $query
        );
    }

    /**
     * @param array<string, string> $entity which figures: the entity and its identifiers
     * @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     * @throws FathomApiException
     */
    private function request(array $entity, array $query): array
    {
        if (!$this->settings->hasApiAccess()) {
            throw new FathomApiException('Fathom API access is not configured (fathom.siteId and fathom.apiToken)');
        }
        if (isset($query['filters']) && is_array($query['filters'])) {
            $query['filters'] = (string)json_encode($query['filters'], JSON_UNESCAPED_SLASHES);
        }
        $url = self::BASE_URL . '/aggregations?' . http_build_query($entity + $query);

        try {
            [$status, $body] = ($this->transport)($url, $this->settings->apiToken());
        } catch (\Throwable $e) {
            throw new FathomApiException('Could not reach the Fathom API: ' . $e->getMessage(), 0, $e);
        }

        if ($status !== 200) {
            $error = is_array($body) && isset($body['error']) && is_string($body['error']) ? $body['error'] : '';
            throw new FathomApiException(trim("Fathom API answered HTTP {$status} {$error}"));
        }
        if (!is_array($body) || !array_is_list($body)) {
            throw new FathomApiException('Fathom API answered with an unexpected body');
        }

        $rows = [];
        foreach ($body as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }
        return $rows;
    }
}
