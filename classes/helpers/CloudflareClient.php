<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use Closure;
use Kirby\Http\Remote;
use Throwable;

/**
 * Calls Cloudflare's GraphQL Analytics API with the site's token.
 *
 * The HTTP call is injectable, so tests never reach the network.
 */
final readonly class CloudflareClient
{
    /** The GraphQL Analytics API endpoint. */
    public const string ENDPOINT = 'https://api.cloudflare.com/client/v4/graphql';

    /** @var Closure(string, string, string): array{0: int, 1: mixed} */
    private Closure $transport;

    /**
     * @param CloudflareSettings $settings the site's Cloudflare settings
     * @param (Closure(string $url, string $token, string $body): array{0: int, 1: mixed})|null $transport
     *     POSTs the JSON body and returns the HTTP status and decoded JSON (default: Kirby's Remote)
     */
    public function __construct(private CloudflareSettings $settings, ?Closure $transport = null)
    {
        $this->transport = $transport ?? static function (string $url, string $token, string $body): array {
            $response = Remote::request($url, [
                'method'  => 'POST',
                'data'    => $body,
                'headers' => [
                    'Authorization: Bearer ' . $token,
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                'timeout' => 30,
            ]);
            return [(int)$response->code(), json_decode((string)$response->content(), true)];
        };
    }

    /**
     * Run a GraphQL query.
     *
     * @param string $query the GraphQL query
     * @return array<mixed> the response's `data`
     * @throws CloudflareApiException if there is no token, or the API answers with an error
     */
    public function query(string $query): array
    {
        if (!$this->settings->hasApiAccess()) {
            throw new CloudflareApiException('No Cloudflare zone ID and API token are configured.');
        }
        try {
            [$status, $body] = ($this->transport)(
                self::ENDPOINT,
                $this->settings->apiToken(),
                (string)json_encode(['query' => $query])
            );
        } catch (Throwable $e) {
            throw new CloudflareApiException('Cloudflare could not be reached: ' . $e->getMessage(), 0, $e);
        }

        $errors = is_array($body) ? self::errorMessages($body) : '';
        if ($status !== 200) {
            throw new CloudflareApiException(
                "Cloudflare's API answered HTTP {$status}" . ($errors !== '' ? ": {$errors}" : '.')
            );
        }
        if (!is_array($body)) {
            throw new CloudflareApiException("Cloudflare's API sent a response that isn't JSON.");
        }
        if ($errors !== '') {
            throw new CloudflareApiException("Cloudflare's API answered: " . $errors);
        }
        if (!is_array($body['data'] ?? null)) {
            throw new CloudflareApiException("Cloudflare's API sent no data.");
        }
        return $body['data'];
    }

    /**
     * The messages in a response's `errors` list, joined.
     *
     * @param array<mixed> $body the decoded response
     * @return string '' if there are none
     */
    private static function errorMessages(array $body): string
    {
        if (!is_array($body['errors'] ?? null)) {
            return '';
        }
        $messages = [];
        foreach ($body['errors'] as $error) {
            $messages[] = is_array($error) && is_string($error['message'] ?? null)
                ? $error['message']
                : 'unknown error';
        }
        return implode('; ', $messages);
    }
}
