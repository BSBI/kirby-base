<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use BSBI\WebBase\helpers\KirbyRetrievalException;

/**
 * Asks each locator in turn and answers with the first location (kirby-base #102).
 *
 * standard() is bsbi-web's getLatLngForPostcode() chain: postcodes.io for a UK
 * postcode, then the BSBI database for an Eircode. When nothing is found and a
 * locator couldn't be asked, that failure is thrown rather than reported as not
 * found, so a caller doesn't cache an outage as "no location".
 */
final readonly class ChainedPostcodeLocator implements PostcodeLocator
{
    /** @var list<PostcodeLocator> */
    private array $locators;

    public function __construct(PostcodeLocator ...$locators)
    {
        $this->locators = array_values($locators);
    }

    /** postcodes.io, then the BSBI database for Eircodes, with their default timeouts. */
    public static function standard(): self
    {
        return new self(new PostcodesIoLocator(), new BsbiDatabasePostcodeLookup());
    }

    public function locate(string $postcode): ?GeoLocation
    {
        $failure = null;
        foreach ($this->locators as $locator) {
            try {
                $location = $locator->locate($postcode);
            } catch (KirbyRetrievalException $e) {
                $failure = $e;
                continue;
            }
            if ($location !== null) {
                return $location;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        return null;
    }
}
