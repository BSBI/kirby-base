<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use InvalidArgumentException;

/**
 * A tetrad's outline, worked out from its key (BSBI/bsbi-web#929; kirby-base #102).
 *
 * This is what lets the tetrad pages be the only record of a square: the map no longer
 * needs a shipped geometry file, because a key such as "S84J" fixes the 2 km square
 * exactly. Three grids, told apart by the key's letters:
 *
 *   - British National Grid, two letters starting H, J, N, O, S or T ("NB21A"):
 *     OSGB36 Transverse Mercator on Airy 1830, Helmert-shifted to WGS84;
 *   - Irish Grid, one letter ("S84J"): Transverse Mercator on Airy Modified,
 *     Helmert-shifted to WGS84;
 *   - Channel Islands, "WA" or "WV" ("WV65W"): MGRS-style 100 km squares of UTM zone 30
 *     on **ED50**, Helmert-shifted to WGS84. The checklist's squares are ED50 squares;
 *     reading them as WGS84 UTM puts them ~239 m out.
 *
 * The Helmert shifts are the standard seven-parameter ones, accurate to a few metres
 * (worst against the checklist export: 5.1 m, at Scilly). That is far finer than a
 * 2 km square drawn on a web map shows. TetradGeometryTest compares every square with
 * the export's outlines.
 *
 * Within a hectad the tetrad letter (DINTY: A–Z without O) runs north first, then east:
 * A is the south-west 2 km square, E the north-west, V the south-east, Z the north-east.
 */
final readonly class TetradGeometry
{
    public const string GRID_BRITISH = GridProjection::GRID_BRITISH;
    public const string GRID_IRISH = GridProjection::GRID_IRISH;
    public const string GRID_CHANNEL_ISLANDS = GridProjection::GRID_CHANNEL_ISLANDS;

    /** Tetrad letters: A–Z without O. */
    private const string DINTY_LETTERS = 'ABCDEFGHIJKLMNPQRSTUVWXYZ';

    private const int TETRAD_METRES = 2000;

    /**
     * @param string $key Normalised key, e.g. "S84J".
     * @param string $grid One of the GRID_ constants.
     * @param int $easting South-west corner, in the grid's metres.
     * @param int $northing South-west corner, in the grid's metres.
     */
    private function __construct(
        public string $key,
        public string $grid,
        private int $easting,
        private int $northing,
    ) {
    }

    /**
     * @param string $key A tetrad key in any case, e.g. "s84j".
     * @throws InvalidArgumentException When the key is not a tetrad on one of the three grids.
     */
    public static function fromKey(string $key): self
    {
        $key = strtoupper(trim($key));
        if (preg_match('/^([A-Z]{1,2})(\d)(\d)([A-Z])$/', $key, $parts) !== 1) {
            throw new InvalidArgumentException('Not a tetrad key: "' . $key . '"');
        }
        [, $letters, $hectadEast, $hectadNorth, $dinty] = $parts;

        $dintyIndex = strpos(self::DINTY_LETTERS, $dinty);
        if ($dintyIndex === false) {
            throw new InvalidArgumentException('Not a tetrad letter: "' . $dinty . '" in "' . $key . '"');
        }

        [$grid, $easting, $northing] = GridProjection::squareOrigin($letters, $key);
        $easting += (int) $hectadEast * 10000 + intdiv($dintyIndex, 5) * self::TETRAD_METRES;
        $northing += (int) $hectadNorth * 10000 + ($dintyIndex % 5) * self::TETRAD_METRES;

        return new self($key, $grid, $easting, $northing);
    }

    /**
     * Whether a key is a tetrad this class can place, without throwing.
     */
    public static function isValidKey(string $key): bool
    {
        try {
            self::fromKey($key);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The south-west corner in the grid's own metres.
     *
     * @return array{int, int} [easting, northing]
     */
    public function southWest(): array
    {
        return [$this->easting, $this->northing];
    }

    /**
     * The outline as a closed GeoJSON ring: south-west, south-east, north-east,
     * north-west, south-west again; each corner [longitude, latitude] in WGS84.
     *
     * @return list<array{float, float}>
     */
    public function ring(): array
    {
        $size = self::TETRAD_METRES;
        $corners = [
            $this->toWgs84($this->easting, $this->northing),
            $this->toWgs84($this->easting + $size, $this->northing),
            $this->toWgs84($this->easting + $size, $this->northing + $size),
            $this->toWgs84($this->easting, $this->northing + $size),
        ];
        $corners[] = $corners[0];
        return $corners;
    }

    /**
     * The square's centre, [longitude, latitude] in WGS84.
     *
     * @return array{float, float}
     */
    public function centre(): array
    {
        $half = intdiv(self::TETRAD_METRES, 2);
        return $this->toWgs84($this->easting + $half, $this->northing + $half);
    }

    /**
     * @return array{float, float} [longitude, latitude]
     */
    private function toWgs84(int $easting, int $northing): array
    {
        return GridProjection::toWgs84($this->grid, $easting, $northing);
    }
}
