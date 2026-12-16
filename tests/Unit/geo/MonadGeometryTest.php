<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\geo;

use BSBI\WebBase\geo\MonadGeometry;
use BSBI\WebBase\geo\TetradGeometry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #836: a monad's square from its grid reference, on the three grids. Tetrads are
 * checked against the checklist export (TetradGeometryTest), so a monad that starts
 * a tetrad must share that tetrad's south-west corner exactly.
 */
final class MonadGeometryTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function monadsStartingATetrad(): array
    {
        return [
            'British' => ['SJ4810', 'SJ41V'],
            'Irish' => ['N1234', 'N13H'],
            'Channel Islands' => ['WV6858', 'WV65Z'],
        ];
    }

    #[DataProvider('monadsStartingATetrad')]
    public function testAMonadStartingATetradSharesItsCorner(string $monad, string $tetrad): void
    {
        $square = MonadGeometry::fromKey($monad);
        $outer = TetradGeometry::fromKey($tetrad);

        self::assertSame($outer->southWest(), $square->southWest());
        self::assertSame($outer->ring()[0], $square->ring()[0], 'same corner in WGS84');
        self::assertSame($outer->grid, $square->grid);
    }

    public function testTheSquareIsOneKilometreAndClosed(): void
    {
        $square = MonadGeometry::fromKey('SJ4810');
        [$east, $north] = $square->southWest();

        self::assertSame([348000, 310000], [$east, $north]);
        $ring = $square->ring();
        self::assertCount(5, $ring);
        self::assertSame($ring[0], $ring[4]);
        // The next monad east starts where this one ends
        self::assertSame(MonadGeometry::fromKey('SJ4910')->ring()[0], $ring[1]);
        // The next monad north starts at this one's north-west corner
        self::assertSame(MonadGeometry::fromKey('SJ4811')->ring()[0], $ring[3]);
    }

    public function testTheCentreIsInsideTheSquare(): void
    {
        $ring = MonadGeometry::fromKey('N1234')->ring();
        [$lon, $lat] = MonadGeometry::fromKey('N1234')->centre();

        $lons = [$ring[0][0], $ring[1][0], $ring[2][0], $ring[3][0]];
        $lats = [$ring[0][1], $ring[1][1], $ring[2][1], $ring[3][1]];
        self::assertGreaterThan(min($lons), $lon);
        self::assertLessThan(max($lons), $lon);
        self::assertGreaterThan(min($lats), $lat);
        self::assertLessThan(max($lats), $lat);
    }

    public function testReferencesAreNormalised(): void
    {
        self::assertSame('SJ4810', MonadGeometry::fromKey(' sj 48 10 ')->key);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notMonads(): array
    {
        return [
            'tetrad' => ['SJ41V'],
            'hectad' => ['SJ41'],
            '100 m' => ['SJ481102'],
            'not a British square' => ['AB1234'],
            'I is not a grid letter' => ['I1234'],
            'empty' => [''],
            'trailing newline' => ["SJ4810\n"],
        ];
    }

    #[DataProvider('notMonads')]
    public function testOtherReferencesAreRefused(string $key): void
    {
        self::assertFalse(MonadGeometry::isValidKey($key));
        $this->expectException(InvalidArgumentException::class);
        MonadGeometry::fromKey($key);
    }
}
