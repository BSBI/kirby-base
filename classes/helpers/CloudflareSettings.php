<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use InvalidArgumentException;

/**
 * A site's Cloudflare settings, from the 'cloudflare' config option. Used to
 * read crawler requests from Cloudflare's GraphQL Analytics API.
 *
 *     // site/config/config.php (committed: none of these are secret)
 *     'cloudflare' => array_merge(
 *         ['zoneId' => '…', 'hostname' => 'docs.example.org'],
 *         is_file(__DIR__ . '/cloudflare.php') ? require __DIR__ . '/cloudflare.php' : []
 *     ),
 *
 *     // site/config/cloudflare.php (gitignored)
 *     return ['apiToken' => '…'];
 *
 * See documentation/cloudflare.md.
 */
final readonly class CloudflareSettings
{
    /**
     * @param string $zoneId the Cloudflare zone ID ('' if not set)
     * @param string $hostname the site's hostname, to separate it from the zone's other sites
     * @param string $apiToken the API token ('' if not set)
     */
    private function __construct(
        private string $zoneId,
        private string $hostname,
        private string $apiToken,
    ) {
    }

    /**
     * Read the 'cloudflare' config option.
     *
     * @param mixed $config the option value (missing or empty means not configured)
     * @param string $defaultHostname the site's own hostname, used when none is configured
     * @return self
     * @throws InvalidArgumentException if a value is present but not text
     */
    public static function fromConfig(mixed $config, string $defaultHostname = ''): self
    {
        $config = is_array($config) ? $config : [];
        $hostname = self::text($config, 'hostname');
        return new self(
            self::text($config, 'zoneId'),
            $hostname !== '' ? $hostname : $defaultHostname,
            self::text($config, 'apiToken')
        );
    }

    /**
     * @return string the Cloudflare zone ID ('' if not set)
     */
    public function zoneId(): string
    {
        return $this->zoneId;
    }

    /**
     * @return string the hostname whose requests are counted
     */
    public function hostname(): string
    {
        return $this->hostname;
    }

    /**
     * Whether the API can be called: a zone ID and a token are both set.
     *
     * @return bool
     */
    public function hasApiAccess(): bool
    {
        return $this->zoneId !== '' && $this->apiToken !== '';
    }

    /**
     * The API token. Only for sending to Cloudflare: never log or display it.
     *
     * @return string
     */
    public function apiToken(): string
    {
        return $this->apiToken;
    }

    /**
     * @param array<mixed> $config
     * @param string $key
     * @return string
     * @throws InvalidArgumentException if the value is not text
     */
    private static function text(array $config, string $key): string
    {
        $value = $config[$key] ?? '';
        if (!is_string($value)) {
            throw new InvalidArgumentException("cloudflare.{$key} must be text");
        }
        return trim($value);
    }
}
