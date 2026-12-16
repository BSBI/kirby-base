<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\geo;

use BSBI\WebBase\geo\TetradGeometry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A tetrad's outline worked out from its key (BSBI/bsbi-web#929), so the tetrad pages
 * can be the only record of a square: no shipped geometry file to keep in step.
 *
 * The load-bearing check compares every square with the outlines in the checklist
 * export (a rounded copy is kept as a test fixture). A wrong grid
 * origin, letter table or datum shifts a whole grid's squares by the same amount, so
 * comparing all of them catches it where a handful of spot checks might not. The
 * Channel Islands are the case that proved the point: the export's squares are ED50
 * UTM squares, and treating them as WGS84 put them ~239 m out.
 */
final class TetradGeometryTest extends TestCase
{
    /** Worst corner error allowed, in metres. Measured: Irish 0.7, British 5.1, CI 1.4. */
    private const float TOLERANCE_METRES = 10.0;

    /**
     * The outlines of every square in the 2026-11-16 checklist export, rounded to 5 dp:
     * the tetrads.json the map shipped before #929. Kept only as the reference this
     * test compares against.
     */
    private const string REFERENCE = __DIR__ . '/fixtures/checklist-2026-11-16-outlines.json';

    public function testEverySquareInTheChecklistExportMatchesItsKey(): void
    {
        $raw = file_get_contents(self::REFERENCE);
        self::assertIsString($raw);
        /** @var array{features: list<array{properties: array{key: string}, geometry: array{coordinates: list<list<array{0: float, 1: float}>>}}>} $data */
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(1000, count($data['features']));

        $failures = [];
        foreach ($data['features'] as $feature) {
            $key = $feature['properties']['key'];
            $worst = self::worstCornerError(
                TetradGeometry::fromKey($key)->ring(),
                $feature['geometry']['coordinates'][0]
            );
            if ($worst > self::TOLERANCE_METRES) {
                $failures[] = sprintf('%s: %.1f m', $key, $worst);
            }
        }

        self::assertSame([], $failures, 'Squares whose worked-out outline is off');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function gridKeys(): array
    {
        return [
            'British' => ['NB21A', TetradGeometry::GRID_BRITISH],
            'British, south-west tip' => ['SV91A', TetradGeometry::GRID_BRITISH],
            'Irish' => ['S84J', TetradGeometry::GRID_IRISH],
            'Channel Islands' => ['WV65W', TetradGeometry::GRID_CHANNEL_ISLANDS],
        ];
    }

    #[DataProvider('gridKeys')]
    public function testTheGridFollowsTheKeysShape(string $key, string $grid): void
    {
        self::assertSame($grid, TetradGeometry::fromKey($key)->grid);
    }

    public function testDintyLettersRunNorthFirstThenEast(): void
    {
        // A is the south-west 2 km square, E the north-west, V the south-east, Z the
        // north-east; O is not used.
        $a = TetradGeometry::fromKey('TQ15A')->southWest();
        $e = TetradGeometry::fromKey('TQ15E')->southWest();
        $v = TetradGeometry::fromKey('TQ15V')->southWest();
        $z = TetradGeometry::fromKey('TQ15Z')->southWest();

        self::assertSame([510000, 150000], $a);
        self::assertSame([510000, 158000], $e);
        self::assertSame([518000, 150000], $v);
        self::assertSame([518000, 158000], $z);
    }

    public function testTheRingIsClosedAndAnticlockwiseFromTheSouthWest(): void
    {
        $ring = TetradGeometry::fromKey('S84J')->ring();

        self::assertCount(5, $ring);
        self::assertSame($ring[0], $ring[4]);
        // South-east corner is east of south-west; north-east is north of south-east.
        self::assertGreaterThan($ring[0][0], $ring[1][0]);
        self::assertGreaterThan($ring[1][1], $ring[2][1]);
    }

    public function testTheCentreIsInsideTheSquare(): void
    {
        $geometry = TetradGeometry::fromKey('S84J');
        [$lng, $lat] = $geometry->centre();
        $ring = $geometry->ring();

        self::assertGreaterThan(min($ring[0][0], $ring[3][0]), $lng);
        self::assertLessThan(max($ring[1][0], $ring[2][0]), $lng);
        self::assertGreaterThan(min($ring[0][1], $ring[1][1]), $lat);
        self::assertLessThan(max($ring[2][1], $ring[3][1]), $lat);
    }

    public function testAlderneysSquareIsOnAlderney(): void
    {
        // WA50T (#999), chosen locally; Alderney is about 5 km by 2 km around 49.71 N, 2.20 W.
        [$lng, $lat] = TetradGeometry::fromKey('WA50T')->centre();

        self::assertEqualsWithDelta(49.71, $lat, 0.02);
        self::assertEqualsWithDelta(-2.20, $lng, 0.03);
    }

    public function testKeysAreAcceptedInAnyCaseAndTrimmed(): void
    {
        self::assertSame('S84J', TetradGeometry::fromKey(' s84j ')->key);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badKeys(): array
    {
        return [
            'empty' => [''],
            'hectad only' => ['S84'],
            'monad' => ['S8040'],
            'DINTY O' => ['S84O'],
            'grid letter I' => ['I84A'],
            'British square that is not on the grid' => ['AA11A'],
            'three grid letters' => ['NNB21A'],
            'Channel Islands square outside WA/WV' => ['WB11A'],
        ];
    }

    #[DataProvider('badKeys')]
    public function testKeysThatAreNotTetradsAreRefused(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        TetradGeometry::fromKey($key);
    }

    #[DataProvider('badKeys')]
    public function testIsValidKeyAgreesWithFromKey(string $key): void
    {
        self::assertFalse(TetradGeometry::isValidKey($key));
        self::assertTrue(TetradGeometry::isValidKey('S84J'));
    }

    /**
     * For each worked-out corner, the distance to the nearest shipped corner; the worst
     * of those. Order-free, so a ring that starts at a different corner still matches.
     *
     * @param list<array{0: float, 1: float}> $computed [lng, lat] pairs.
     * @param list<array{0: float, 1: float}> $shipped [lng, lat] pairs.
     */
    private static function worstCornerError(array $computed, array $shipped): float
    {
        $worst = 0.0;
        foreach (array_slice($computed, 0, 4) as $corner) {
            $nearest = INF;
            foreach (array_slice($shipped, 0, 4) as $other) {
                $nearest = min($nearest, self::metres($corner, $other));
            }
            $worst = max($worst, $nearest);
        }
        return $worst;
    }

    /**
     * @param array{0: float, 1: float} $a
     * @param array{0: float, 1: float} $b
     */
    private static function metres(array $a, array $b): float
    {
        $dLat = ($a[1] - $b[1]) * 111320;
        $dLng = ($a[0] - $b[0]) * 111320 * cos(deg2rad($a[1]));
        return hypot($dLat, $dLng);
    }
}
