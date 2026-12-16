<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use BSBI\WebBase\helpers\KirbyRetrievalException;

/**
 * Turns a postcode or Eircode into a location (kirby-base #102).
 *
 * Not found and unavailable are different answers: null means the service
 * answered and has no location for it; an exception means it couldn't be asked.
 * A caller that keeps answers should cache only the first, and should note that a
 * full Eircode identifies one address.
 */
interface PostcodeLocator
{
    /**
     * @param string $postcode a UK postcode or an Eircode, any case, one space or none
     * @return GeoLocation|null null when there is no location for it, or it isn't a postcode
     * @throws KirbyRetrievalException when the service couldn't be asked
     */
    public function locate(string $postcode): ?GeoLocation;
}
