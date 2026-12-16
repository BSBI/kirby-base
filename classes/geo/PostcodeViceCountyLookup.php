<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use BSBI\WebBase\helpers\KirbyRetrievalException;

/**
 * Resolves a postcode to the vice-county code(s) that cover it.
 *
 * From bsbi-web's beacon\PostcodeViceCountyLookup (kirby-base #102). Abstracted so a
 * whole-database audit can be tested without the network, and so the
 * expensive real lookup can be wrapped in a cache ({@see CachingPostcodeLookup}) without
 * either side knowing about the other.
 *
 */
interface PostcodeViceCountyLookup
{
    /**
     * Vice-county codes directly matching the postcode, in the order the source returns
     * them. An empty array means the postcode is valid but covers no vice county (an
     * overseas address, say) — distinct from a failure, which throws.
     *
     * @param string $postcode the postcode to resolve
     * @return string[] the matching vice-county codes, possibly empty
     * @throws KirbyRetrievalException if the lookup could not be performed
     */
    public function getViceCountyCodes(string $postcode): array;
}
