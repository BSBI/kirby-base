<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use InvalidArgumentException;

/**
 * A monad's (1 km square's) outline from its grid reference (bsbi-web #836, kirby-base #102), for maps drawn
 * from references alone: the DDb answers with "SJ4810", and the website draws the
 * square. British ("SJ4810"), Irish ("N1234") and Channel Islands ("WV6858")
 * references; the projection maths is GridProjection's, shared with Local Change's
 * TetradGeometry.
 */
final readonly class MonadGeometry
{
    private const int MONAD_METRES = 1000;

    /**
     * @param string $key normalised reference, e.g. "SJ4810"
     * @param string $grid one of GridProjection's GRID_ constants
     */
    private function __construct(
        public string $key,
        public string $grid,
        private int $easting,
        private int $northing,
    ) {
    }

    /**
     * @param string $key a monad reference in any case, spaces allowed ("sj 48 10")
     * @throws InvalidArgumentException when it isn't a monad on one of the three grids
     */
    public static function fromKey(string $key): self
    {
        $key = strtoupper(str_replace(' ', '', $key));
        if (preg_match('/^([A-Z]{1,2})(\d{2})(\d{2})\z/', $key, $parts) !== 1) {
            throw new InvalidArgumentException('Not a monad reference: "' . $key . '"');
        }
        [, $letters, $east, $north] = $parts;
        [$grid, $easting, $northing] = GridProjection::squareOrigin($letters, $key);
        return new self(
            $key,
            $grid,
            $easting + (int) $east * self::MONAD_METRES,
            $northing + (int) $north * self::MONAD_METRES
        );
    }

    /**
     * Whether a reference is a monad this class can place, without throwing.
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
        $size = self::MONAD_METRES;
        $corners = [
            GridProjection::toWgs84($this->grid, $this->easting, $this->northing),
            GridProjection::toWgs84($this->grid, $this->easting + $size, $this->northing),
            GridProjection::toWgs84($this->grid, $this->easting + $size, $this->northing + $size),
            GridProjection::toWgs84($this->grid, $this->easting, $this->northing + $size),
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
        $half = intdiv(self::MONAD_METRES, 2);
        return GridProjection::toWgs84($this->grid, $this->easting + $half, $this->northing + $half);
    }
}
