<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

/**
 * Map areas as Leaflet bounds, [[south, west], [north, east]]: the UK (which takes in
 * Ireland), the nations, and the Channel Islands, with their Welsh names. From
 * bsbi-web's models/maps/MapBounds (kirby-base #102).
 */
final class MapBounds
{
    /** The area a map defaults to, and the outer limit for maxBounds. */
    public const string DEFAULT_AREA = 'UK';

    /**
     * @return array<string, array<int, array<int, float>>>
     */
    public static function getBounds(): array
    {
        return [
            'UK' => [ [49.0, -12.5], [61.0, 2.5] ],
            'England' => [ [49.90, -5.75], [55.81, 1.76] ],
            'Lloegr' => [ [49.90, -5.75], [55.81, 1.76] ],
            'Scotland' => [ [54.50, -8.80], [61.00, -0.70] ],
            'Alban' => [ [54.50, -8.80], [61.00, -0.70] ],
            'Wales'   => [ [51.30, -5.50], [53.50, -2.60] ],
            'Cymru'   => [ [51.30, -5.50], [53.50, -2.60] ],
            'Ireland' => [ [51.20, -11.50], [55.50, -4.50] ],
            'Iwerddon' => [ [51.20, -11.50], [55.50, -4.50] ],
            'Channel Islands' => [ [48.90, -2.80], [49.80, -1.80] ]
        ];
    }
}
