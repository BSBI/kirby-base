<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use BSBI\WebBase\helpers\KirbyRetrievalException;
use Kirby\Cache\Cache;
use Throwable;

/**
 * Memoises postcode → vice-county lookups (from bsbi-web, kirby-base #102).
 *
 * A whole-database audit asks the same question thousands of times: neighbours share a
 * postcode, and the scan runs one chunk per request, so without this the postcode API
 * would carry the entire cost of every run. Results are held in memory for the life of
 * the object and, when a cache is supplied, persisted across requests and re-runs.
 *
 * Negative results (a postcode covering no vice county) are cached too — overseas
 * addresses and typos are exactly the values most likely to recur.
 *
 * A *failed* lookup is never cached: the failure is transient, and storing it would
 * poison every later run.
 *
 */
final class CachingPostcodeLookup implements PostcodeViceCountyLookup
{
    private const string CACHE_PREFIX = 'beacon_vc_postcode_';

    /** @var array<string, string[]> normalised postcode → codes, for this object's lifetime */
    private array $memo = [];

    /**
     * @param PostcodeViceCountyLookup $inner the lookup to memoise
     * @param Cache|null $cache persistent cache, or null to memoise in memory only
     * @param int $ttlMinutes how long a cached result stays valid (default 30 days —
     *                        vice-county boundaries do not move)
     */
    public function __construct(
        private readonly PostcodeViceCountyLookup $inner,
        private readonly ?Cache $cache = null,
        private readonly int $ttlMinutes = 43200,
    ) {
    }

    /**
     * Normalises a postcode for cache matching: upper case, all whitespace removed, so
     * "gu1 1aa" and "GU11AA" are one key.
     *
     * @param string $postcode the raw postcode
     * @return string the normalised form
     */
    public static function normalise(string $postcode): string
    {
        return strtoupper(preg_replace('/\s+/', '', $postcode) ?? '');
    }

    /**
     * @param string $postcode the postcode to resolve
     * @return string[] the matching vice-county codes, possibly empty
     * @throws KirbyRetrievalException if the lookup could not be performed
     */
    public function getViceCountyCodes(string $postcode): array
    {
        $key = self::normalise($postcode);

        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        $cached = $this->readCache($key);
        if ($cached !== null) {
            return $this->memo[$key] = $cached;
        }

        $codes = $this->inner->getViceCountyCodes($postcode);

        $this->memo[$key] = $codes;
        $this->writeCache($key, $codes);

        return $codes;
    }

    /**
     * @param string $key the normalised postcode
     * @return string[]|null the cached codes, or null on a miss or unusable cache
     */
    private function readCache(string $key): ?array
    {
        if ($this->cache === null) {
            return null;
        }

        try {
            $value = $this->cache->get(self::CACHE_PREFIX . $key);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($value)) {
            return null;
        }

        $codes = [];
        foreach ($value as $code) {
            if (is_scalar($code)) {
                $codes[] = (string) $code;
            }
        }

        return $codes;
    }

    /**
     * @param string $key the normalised postcode
     * @param string[] $codes the codes to store
     */
    private function writeCache(string $key, array $codes): void
    {
        if ($this->cache === null) {
            return;
        }

        try {
            $this->cache->set(self::CACHE_PREFIX . $key, $codes, $this->ttlMinutes);
        } catch (Throwable) {
            // A cache failure must never fail the scan; the memo still covers this run.
        }
    }
}
