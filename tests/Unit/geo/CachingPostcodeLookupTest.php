<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\geo;

use BSBI\WebBase\geo\CachingPostcodeLookup;
use BSBI\WebBase\geo\PostcodeViceCountyLookup;
use BSBI\WebBase\helpers\KirbyRetrievalException;
use Kirby\Cache\MemoryCache;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CachingPostcodeLookup — the memo in front of the postcode API that keeps a
 * whole-database scan from asking the same question thousands of times.
 */
final class CachingPostcodeLookupTest extends TestCase
{
    public function testSecondCallForTheSamePostcodeDoesNotReachTheApi(): void
    {
        $inner  = new CountingPostcodeLookup(['17']);
        $lookup = new CachingPostcodeLookup($inner, new MemoryCache());

        $this->assertSame(['17'], $lookup->getViceCountyCodes('GU1 1AA'));
        $this->assertSame(['17'], $lookup->getViceCountyCodes('GU1 1AA'));

        $this->assertSame(1, $inner->calls);
    }

    public function testPostcodesAreMatchedIgnoringCaseAndSpacing(): void
    {
        $inner  = new CountingPostcodeLookup(['17']);
        $lookup = new CachingPostcodeLookup($inner, new MemoryCache());

        $lookup->getViceCountyCodes('GU1 1AA');
        $lookup->getViceCountyCodes('gu11aa');
        $lookup->getViceCountyCodes('  Gu1  1aa ');

        $this->assertSame(1, $inner->calls);
    }

    /**
     * Unresolvable postcodes are the ones most likely to repeat across a scan (overseas
     * addresses, typos), so a negative result must be cached too.
     */
    public function testAnEmptyResultIsCached(): void
    {
        $inner  = new CountingPostcodeLookup([]);
        $lookup = new CachingPostcodeLookup($inner, new MemoryCache());

        $this->assertSame([], $lookup->getViceCountyCodes('75008'));
        $this->assertSame([], $lookup->getViceCountyCodes('75008'));

        $this->assertSame(1, $inner->calls);
    }

    public function testDifferentPostcodesAreLookedUpSeparately(): void
    {
        $inner  = new CountingPostcodeLookup(['17']);
        $lookup = new CachingPostcodeLookup($inner, new MemoryCache());

        $lookup->getViceCountyCodes('GU1 1AA');
        $lookup->getViceCountyCodes('KT1 1AA');

        $this->assertSame(2, $inner->calls);
    }

    /**
     * A transport failure is transient — caching it would poison every later run, so the
     * exception propagates and nothing is stored.
     */
    public function testAFailedLookupIsNotCached(): void
    {
        $inner  = new FailingThenSucceedingLookup(['17']);
        $lookup = new CachingPostcodeLookup($inner, new MemoryCache());

        try {
            $lookup->getViceCountyCodes('GU1 1AA');
            $this->fail('Expected the first lookup to throw');
        } catch (KirbyRetrievalException) {
            // expected
        }

        $this->assertSame(['17'], $lookup->getViceCountyCodes('GU1 1AA'));
    }

    public function testWorksWithoutACache(): void
    {
        $inner  = new CountingPostcodeLookup(['17']);
        $lookup = new CachingPostcodeLookup($inner, null);

        $this->assertSame(['17'], $lookup->getViceCountyCodes('GU1 1AA'));
        $this->assertSame(['17'], $lookup->getViceCountyCodes('GU1 1AA'));

        // Still memoised in memory for the life of the object, even with no cache backend.
        $this->assertSame(1, $inner->calls);
    }
}

/**
 * Counts how many times the real lookup would have been called.
 */
final class CountingPostcodeLookup implements PostcodeViceCountyLookup
{
    public int $calls = 0;

    /** @param string[] $codes */
    public function __construct(private readonly array $codes)
    {
    }

    /** @return string[] */
    public function getViceCountyCodes(string $postcode): array
    {
        $this->calls++;
        return $this->codes;
    }
}

/**
 * Fails once, then succeeds — models a transient postcode API outage.
 */
final class FailingThenSucceedingLookup implements PostcodeViceCountyLookup
{
    private bool $failed = false;

    /** @param string[] $codes */
    public function __construct(private readonly array $codes)
    {
    }

    /** @return string[] */
    public function getViceCountyCodes(string $postcode): array
    {
        if ($this->failed === false) {
            $this->failed = true;
            throw new KirbyRetrievalException('transient failure');
        }
        return $this->codes;
    }
}
