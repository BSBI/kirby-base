<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use InvalidArgumentException;

/**
 * Grid squares to WGS84, shared by GridReference, TetradGeometry and MonadGeometry
 * (from bsbi-web's Local Change #929 and #836; kirby-base #102). Three grids, told apart by a reference's letters:
 *
 *   - British National Grid, two letters starting H, J, N, O, S or T ("SJ4810"):
 *     OSGB36 Transverse Mercator on Airy 1830, Helmert-shifted to WGS84;
 *   - Irish Grid, one letter ("N1234"): Transverse Mercator on Airy Modified,
 *     Helmert-shifted to WGS84;
 *   - Channel Islands, "WA" or "WV": MGRS-style 100 km squares of UTM zone 30 on
 *     **ED50**, Helmert-shifted to WGS84. The checklist's squares are ED50 squares;
 *     reading them as WGS84 UTM puts them ~239 m out.
 *
 * The Helmert shifts are the standard seven-parameter ones, accurate to a few metres,
 * far finer than a 1 or 2 km square drawn on a web map shows.
 */
final class GridProjection
{
    public const string GRID_BRITISH = 'british';
    public const string GRID_IRISH = 'irish';
    public const string GRID_CHANNEL_ISLANDS = 'channel-islands';

    /** Grid letters: A–Z without I, in a 5 × 5 block from the north-west. */
    private const string GRID_LETTERS = 'ABCDEFGHJKLMNOPQRSTUVWXYZ';

    /** The 500 km squares Britain's 100 km squares fall in. */
    private const string BRITISH_FIRST_LETTERS = 'HJNOST';

    /** MGRS row letters (A–V without I and O); zone 30 is even, so rows start at F. */
    private const string MGRS_ROW_LETTERS = 'ABCDEFGHJKLMNPQRSTUV';

    /** MGRS column letters for zone 30 (a zone divisible by 3 uses S–Z). */
    private const string MGRS_COLUMN_LETTERS = 'STUVWXYZ';

    /** The Channel Islands' 100 km squares. */
    private const array CHANNEL_ISLANDS_SQUARES = ['WA', 'WV'];

    /** Decimal places kept on output: 1e-5 degrees is about 1 m. */
    private const int PRECISION = 5;

    /**
     * Ellipsoid (a, b), projection (scale, origin latitude and longitude in degrees,
     * false easting, false northing) and the Helmert shift to WGS84 (tx, ty, tz in
     * metres, scale in ppm, rx, ry, rz in arcseconds), per grid.
     *
     * @var array<string, array{ellipsoid: array{float, float}, projection: array{float, float, float, float, float}, helmert: array{float, float, float, float, float, float, float}}>
     */
    private const array DATUMS = [
        self::GRID_BRITISH => [
            'ellipsoid' => [6377563.396, 6356256.909],
            'projection' => [0.9996012717, 49.0, -2.0, 400000.0, -100000.0],
            'helmert' => [446.448, -125.157, 542.060, -20.4894, 0.1502, 0.2470, 0.8421],
        ],
        self::GRID_IRISH => [
            'ellipsoid' => [6377340.189, 6356034.447],
            'projection' => [1.000035, 53.5, -8.0, 200000.0, 250000.0],
            'helmert' => [482.53, -130.596, 564.557, 8.15, -1.042, -0.214, -0.631],
        ],
        self::GRID_CHANNEL_ISLANDS => [
            'ellipsoid' => [6378388.0, 6356911.946],
            'projection' => [0.9996, 0.0, -3.0, 500000.0, 0.0],
            'helmert' => [-87.0, -98.0, -121.0, 0.0, 0.0, 0.0, 0.0],
        ],
    ];

    private const float WGS84_A = 6378137.0;
    private const float WGS84_B = 6356752.314245;

    /**
     * The grid and the 100 km square's south-west corner for a grid reference's letters.
     *
     * @param string $letters one letter (Irish Grid) or two (British, or Channel Islands WA/WV)
     * @param string $key the whole reference, for error messages
     *
     * @return array{string, int, int}
     * @throws InvalidArgumentException
     */
    public static function squareOrigin(string $letters, string $key): array
    {
        if (strlen($letters) === 1) {
            $index = strpos(self::GRID_LETTERS, $letters);
            if ($index === false) {
                throw new InvalidArgumentException('Not an Irish grid letter in "' . $key . '"');
            }
            return [self::GRID_IRISH, ($index % 5) * 100000, (4 - intdiv($index, 5)) * 100000];
        }

        if (in_array($letters, self::CHANNEL_ISLANDS_SQUARES, true)) {
            $column = strpos(self::MGRS_COLUMN_LETTERS, $letters[0]);
            $row = strpos(self::MGRS_ROW_LETTERS, $letters[1]);
            if ($column === false || $row === false) {
                throw new InvalidArgumentException('Not a Channel Islands square in "' . $key . '"');
            }
            // Zone 30 rows are offset by 5 letters; the 2,000 km cycle that holds the
            // islands starts at 4,000 km north.
            return [self::GRID_CHANNEL_ISLANDS, ($column + 1) * 100000, (($row - 5 + 20) % 20) * 100000 + 4000000];
        }

        $first = strpos(self::GRID_LETTERS, $letters[0]);
        $second = strpos(self::GRID_LETTERS, $letters[1]);
        if ($first === false || $second === false || !str_contains(self::BRITISH_FIRST_LETTERS, $letters[0])) {
            throw new InvalidArgumentException('Not a British, Irish or Channel Islands square in "' . $key . '"');
        }
        $easting = ((($first - 2) % 5 + 5) % 5 * 5 + $second % 5) * 100000;
        $northing = (19 - intdiv($first, 5) * 5 - intdiv($second, 5)) * 100000;
        return [self::GRID_BRITISH, $easting, $northing];
    }

    /**
     * A point in a grid's own metres, as [longitude, latitude] in WGS84.
     *
     * @param string $grid one of the GRID_ constants
     * @return array{float, float} [longitude, latitude]
     */
    public static function toWgs84(string $grid, int|float $easting, int|float $northing): array
    {
        $datum = self::DATUMS[$grid];
        [$a, $b] = $datum['ellipsoid'];
        [$lat, $lng] = self::inverseTransverseMercator((float) $easting, (float) $northing, $a, $b, $datum['projection']);
        [$lat, $lng] = self::helmert($lat, $lng, $a, $b, $datum['helmert']);
        return [round($lng, self::PRECISION), round($lat, self::PRECISION)];
    }

    /**
     * Grid metres to latitude and longitude (radians) on the grid's own ellipsoid; the
     * Ordnance Survey's published series.
     *
     * @param array{float, float, float, float, float} $projection
     * @return array{float, float}
     */
    private static function inverseTransverseMercator(float $e, float $n, float $a, float $b, array $projection): array
    {
        [$f0, $lat0, $lng0, $e0, $n0] = $projection;
        $lat0 = deg2rad($lat0);
        $lng0 = deg2rad($lng0);
        $e2 = 1 - ($b * $b) / ($a * $a);
        $nn = ($a - $b) / ($a + $b);

        $lat = $lat0;
        $m = 0.0;
        do {
            $lat = ($n - $n0 - $m) / ($a * $f0) + $lat;
            $ma = (1 + $nn + 5 / 4 * $nn ** 2 + 5 / 4 * $nn ** 3) * ($lat - $lat0);
            $mb = (3 * $nn + 3 * $nn ** 2 + 21 / 8 * $nn ** 3) * sin($lat - $lat0) * cos($lat + $lat0);
            $mc = (15 / 8 * $nn ** 2 + 15 / 8 * $nn ** 3) * sin(2 * ($lat - $lat0)) * cos(2 * ($lat + $lat0));
            $md = 35 / 24 * $nn ** 3 * sin(3 * ($lat - $lat0)) * cos(3 * ($lat + $lat0));
            $m = $b * $f0 * ($ma - $mb + $mc - $md);
        } while (abs($n - $n0 - $m) >= 0.00001);

        $sin = sin($lat);
        $nu = $a * $f0 / sqrt(1 - $e2 * $sin ** 2);
        $rho = $a * $f0 * (1 - $e2) / (1 - $e2 * $sin ** 2) ** 1.5;
        $eta2 = $nu / $rho - 1;
        $tan = tan($lat);
        $sec = 1 / cos($lat);

        $vii = $tan / (2 * $rho * $nu);
        $viii = $tan / (24 * $rho * $nu ** 3) * (5 + 3 * $tan ** 2 + $eta2 - 9 * $tan ** 2 * $eta2);
        $ix = $tan / (720 * $rho * $nu ** 5) * (61 + 90 * $tan ** 2 + 45 * $tan ** 4);
        $x = $sec / $nu;
        $xi = $sec / (6 * $nu ** 3) * ($nu / $rho + 2 * $tan ** 2);
        $xii = $sec / (120 * $nu ** 5) * (5 + 28 * $tan ** 2 + 24 * $tan ** 4);
        $xiia = $sec / (5040 * $nu ** 7) * (61 + 662 * $tan ** 2 + 1320 * $tan ** 4 + 720 * $tan ** 6);

        $de = $e - $e0;
        return [
            $lat - $vii * $de ** 2 + $viii * $de ** 4 - $ix * $de ** 6,
            $lng0 + $x * $de - $xi * $de ** 3 + $xii * $de ** 5 - $xiia * $de ** 7,
        ];
    }

    /**
     * Latitude and longitude (radians) on one ellipsoid to degrees on WGS84, by a
     * seven-parameter Helmert shift through Cartesian coordinates.
     *
     * @param array{float, float, float, float, float, float, float} $shift
     * @return array{float, float} [latitude, longitude] in degrees
     */
    private static function helmert(float $lat, float $lng, float $a, float $b, array $shift): array
    {
        $e2 = 1 - ($b * $b) / ($a * $a);
        $nu = $a / sqrt(1 - $e2 * sin($lat) ** 2);
        $x = $nu * cos($lat) * cos($lng);
        $y = $nu * cos($lat) * sin($lng);
        $z = (1 - $e2) * $nu * sin($lat);

        [$tx, $ty, $tz, $ppm, $rx, $ry, $rz] = $shift;
        $s = 1 + $ppm / 1e6;
        $rx = deg2rad($rx / 3600);
        $ry = deg2rad($ry / 3600);
        $rz = deg2rad($rz / 3600);
        $x2 = $tx + $x * $s - $y * $rz + $z * $ry;
        $y2 = $ty + $x * $rz + $y * $s - $z * $rx;
        $z2 = $tz - $x * $ry + $y * $rx + $z * $s;

        $e2 = 1 - (self::WGS84_B ** 2) / (self::WGS84_A ** 2);
        $p = hypot($x2, $y2);
        $lat2 = atan2($z2, $p * (1 - $e2));
        for ($i = 0; $i < 10; $i++) {
            $nu = self::WGS84_A / sqrt(1 - $e2 * sin($lat2) ** 2);
            $lat2 = atan2($z2 + $e2 * $nu * sin($lat2), $p);
        }

        return [rad2deg($lat2), rad2deg(atan2($y2, $x2))];
    }
}
