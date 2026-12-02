<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use InvalidArgumentException;

/**
 * A site's Fathom Analytics settings, from the 'fathom' config option.
 *
 * Kept in a gitignored file beside config.php, because the API token is a
 * secret. See documentation/fathom.md.
 *
 *     // site/config/config.php
 *     'fathom' => is_file(__DIR__ . '/fathom.php') ? require __DIR__ . '/fathom.php' : [],
 *
 *     // site/config/fathom.php (gitignored)
 *     return ['siteId' => 'ABCDEFGH', 'apiToken' => '…'];
 *
 * `dashboardUrl` (optional, not secret) is the address of the site's Fathom
 * dashboard, linked from the Panel's Stats view.
 */
final readonly class FathomSettings
{
    /**
     * @param string $siteId the Fathom site ID ('' if not set)
     * @param string $apiToken the API token ('' if not set)
     * @param string $dashboardUrl the site's Fathom dashboard address ('' if not set)
     */
    private function __construct(
        private string $siteId,
        private string $apiToken,
        private string $dashboardUrl = '',
    ) {
    }

    /**
     * Read the 'fathom' config option.
     *
     * @param mixed $config the option value (missing or empty means not configured)
     * @return self
     * @throws InvalidArgumentException if a value is present but not text
     */
    public static function fromConfig(mixed $config): self
    {
        if (!is_array($config)) {
            return new self('', '');
        }
        return new self(
            self::text($config, 'siteId'),
            self::text($config, 'apiToken'),
            self::webAddress($config['dashboardUrl'] ?? null)
        );
    }

    /**
     * The Fathom site ID, as used by the tracking script.
     *
     * @return string '' if not set
     */
    public function siteId(): string
    {
        return $this->siteId;
    }

    /**
     * Whether the API can be called: a site ID and a token are both set.
     *
     * @return bool
     */
    public function hasApiAccess(): bool
    {
        return $this->siteId !== '' && $this->apiToken !== '';
    }

    /**
     * The API token. Only for sending to Fathom: never log or display it.
     *
     * @return string
     */
    public function apiToken(): string
    {
        return $this->apiToken;
    }

    /**
     * The address of the site's Fathom dashboard, for a "See more" link.
     *
     * @return string '' if not set, or not an http(s) address
     */
    public function dashboardUrl(): string
    {
        return $this->dashboardUrl;
    }

    /**
     * An http(s) address, or '' for anything else. Lenient rather than
     * throwing, because the tracking snippet reads these settings on every
     * page and a bad link must not break it.
     *
     * @param mixed $value
     * @return string
     */
    private static function webAddress(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));
        $isWeb = in_array($scheme, ['http', 'https'], true) && filter_var($value, FILTER_VALIDATE_URL) !== false;
        return $isWeb ? $value : '';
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
            throw new InvalidArgumentException("fathom.{$key} must be text");
        }
        return trim($value);
    }
}
