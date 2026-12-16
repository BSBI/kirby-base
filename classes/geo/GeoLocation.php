<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

/**
 * A point in WGS84, and where it came from (kirby-base #102).
 */
final readonly class GeoLocation
{
    /** postcodes.io, for a UK postcode (Great Britain and Northern Ireland). */
    public const string FROM_POSTCODES_IO = 'postcodes.io';

    /** The BSBI database's grid reference for an Irish Eircode. */
    public const string FROM_EIRCODE = 'eircode';

    /**
     * @param float $lat latitude in degrees
     * @param float $lng longitude in degrees
     * @param string $source one of the FROM_ constants
     */
    public function __construct(
        public float $lat,
        public float $lng,
        public string $source,
    ) {
    }
}
