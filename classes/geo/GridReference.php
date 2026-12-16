<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use InvalidArgumentException;

/**
 * A grid reference of any precision, from a 100 km square ("SJ") to 1 m
 * ("SJ4811020345"), on the British, Irish or Channel Islands grid (kirby-base #102).
 *
 * It is what the BSBI database answers for a postcode or Eircode (`matchGridRef`),
 * so a location can be worked out from a reference alone. The maths is
 * GridProjection's, shared with TetradGeometry and MonadGeometry; a monad
 * reference gives the monad's own corner and centre.
 */
final readonly class GridReference
{
    /**
     * @param string $reference normalised, e.g. "SJ481102"
     * @param string $grid one of GridProjection's GRID_ constants
     * @param int $precisionMetres the side of the square the reference names
     */
    private function __construct(
        public string $reference,
        public string $grid,
        public int $precisionMetres,
        private int $easting,
        private int $northing,
    ) {
    }

    /**
     * @param string $reference in any case, spaces allowed ("sj 481 102")
     * @throws InvalidArgumentException when it isn't a reference on one of the three grids
     */
    public static function fromString(string $reference): self
    {
        $reference = strtoupper(str_replace(' ', '', $reference));
        if (preg_match('/^([A-Z]{1,2})((?:\d\d){0,5})\z/', $reference, $parts) !== 1) {
            throw new InvalidArgumentException('Not a grid reference: "' . $reference . '"');
        }
        [, $letters, $digits] = $parts;
        [$grid, $easting, $northing] = GridProjection::squareOrigin($letters, $reference);
        $half = intdiv(strlen($digits), 2);
        $precision = 10 ** (5 - $half);
        if ($half > 0) {
            $easting += (int) substr($digits, 0, $half) * $precision;
            $northing += (int) substr($digits, $half) * $precision;
        }
        return new self($reference, $grid, $precision, $easting, $northing);
    }

    /**
     * Whether a string is a reference this class can place, without throwing.
     */
    public static function isValid(string $reference): bool
    {
        try {
            self::fromString($reference);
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
     * The centre of the square the reference names, [longitude, latitude] in WGS84.
     *
     * @return array{float, float}
     */
    public function centre(): array
    {
        $half = $this->precisionMetres / 2;
        return GridProjection::toWgs84($this->grid, $this->easting + $half, $this->northing + $half);
    }
}
