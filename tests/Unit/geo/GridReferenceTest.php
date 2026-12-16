<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\geo;

use BSBI\WebBase\geo\GridProjection;
use BSBI\WebBase\geo\GridReference;
use BSBI\WebBase\geo\MonadGeometry;
use BSBI\WebBase\helpers\GeoHelper;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A grid reference of any precision, on the British, Irish or Channel Islands grid
 * (kirby-base #102): what the BSBI database answers for a postcode or Eircode.
 */
final class GridReferenceTest extends TestCase
{
    /**
     * @return array<string, array{string, string, int}>
     */
    public static function references(): array
    {
        return [
            '100 km, British' => ['SJ', GridProjection::GRID_BRITISH, 100000],
            'hectad' => ['SJ41', GridProjection::GRID_BRITISH, 10000],
            'monad, Irish' => ['N1234', GridProjection::GRID_IRISH, 1000],
            '100 m' => ['SJ481102', GridProjection::GRID_BRITISH, 100],
            '10 m, Irish (an Eircode answer)' => ['W65977114', GridProjection::GRID_IRISH, 10],
            '1 m' => ['SJ4811020345', GridProjection::GRID_BRITISH, 1],
            'Channel Islands' => ['WV6858', GridProjection::GRID_CHANNEL_ISLANDS, 1000],
        ];
    }

    #[DataProvider('references')]
    public function testTheGridAndPrecisionFollowTheReference(string $reference, string $grid, int $metres): void
    {
        $parsed = GridReference::fromString($reference);
        self::assertSame($grid, $parsed->grid);
        self::assertSame($metres, $parsed->precisionMetres);
    }

    public function testAMonadReferenceHasTheMonadsCornerAndCentre(): void
    {
        $reference = GridReference::fromString('SJ4810');
        $monad = MonadGeometry::fromKey('SJ4810');
        self::assertSame($monad->southWest(), $reference->southWest());
        self::assertSame($monad->centre(), $reference->centre());
    }

    /**
     * bsbi-web's Eircode lookup gives GeoHelper the database's grid reference; for
     * T12 Y337 (Cork) that is W65977114. The square is 10 m, so its centre and
     * GeoHelper's south-west corner agree to within a few metres.
     */
    public function testAnIrishReferenceAgreesWithGeoHelper(): void
    {
        [$lng, $lat] = GridReference::fromString('W65977114')->centre();
        $corner = GeoHelper::irishGridRefToLatLng('W65977114');
        self::assertNotNull($corner);
        self::assertEqualsWithDelta($corner[0], $lat, 0.0002);
        self::assertEqualsWithDelta($corner[1], $lng, 0.0003);
        self::assertEqualsWithDelta(51.89, $lat, 0.02);
        self::assertEqualsWithDelta(-8.47, $lng, 0.05);
    }

    public function testABritishReferenceAgreesWithGeoHelper(): void
    {
        [$lng, $lat] = GridReference::fromString('SJ4811020345')->centre();
        $corner = GeoHelper::gbGridRefToLatLng('SJ4811020345');
        self::assertNotNull($corner);
        self::assertEqualsWithDelta($corner[0], $lat, 0.0002);
        self::assertEqualsWithDelta($corner[1], $lng, 0.0003);
    }

    public function testReferencesAreNormalised(): void
    {
        self::assertSame('SJ481102', GridReference::fromString(' sj 481 102 ')->reference);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notReferences(): array
    {
        return [
            'empty' => [''],
            'odd digits' => ['SJ481'],
            'too many digits' => ['SJ481102034567'],
            'a tetrad' => ['SJ41V'],
            'I is not a grid letter' => ['I1234'],
            'not a British square' => ['AB1234'],
            'three letters' => ['NSJ12'],
            'trailing newline' => ["SJ4810\n"],
        ];
    }

    #[DataProvider('notReferences')]
    public function testOtherStringsAreRefused(string $reference): void
    {
        self::assertFalse(GridReference::isValid($reference));
        $this->expectException(InvalidArgumentException::class);
        GridReference::fromString($reference);
    }
}
