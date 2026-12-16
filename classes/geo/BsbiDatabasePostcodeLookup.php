<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use BSBI\WebBase\helpers\KirbyRetrievalException;
use Closure;

/**
 * The BSBI database's postcode API, https://database.bsbi.org/api/postcodevc.php
 * (from bsbi-web's beacon\BsbiDatabasePostcodeLookup; kirby-base #102). For a UK
 * postcode or an Eircode it answers the vice counties (`directMatchVCCodes`), a grid
 * reference (`matchGridRef`) and the country (`countryCode`).
 *
 * As a locator it answers Eircodes only, as bsbi-web's getLatLngForPostcode() does:
 * `countryCode` IE, the grid reference's centre (GridReference). UK postcodes are
 * postcodes.io's; ChainedPostcodeLocator puts the two together.
 *
 * A full Eircode identifies one address: it goes to BSBI's own server and nowhere
 * else, and a caller keeping answers should key them on something coarser.
 */
final readonly class BsbiDatabasePostcodeLookup implements PostcodeLocator, PostcodeViceCountyLookup
{
    private const string API_URL = 'https://database.bsbi.org/api/postcodevc.php';

    /** @var Closure(string): string */
    private Closure $transport;

    /**
     * @param int $timeoutSeconds how long to wait for the API before giving up. A
     *        whole-database scan makes thousands of these calls, so a hung request must
     *        not stall the run
     * @param (Closure(string): string)|null $transport given the URL, the body; throws
     *        KirbyRetrievalException when it can't be fetched. Injectable for tests
     */
    public function __construct(int $timeoutSeconds = 10, ?Closure $transport = null, string $userAgent = 'BSBI Web/1.0')
    {
        $this->transport = $transport ?? static function (string $url) use ($timeoutSeconds, $userAgent): string {
            $context = stream_context_create([
                'http' => [
                    'header'  => 'User-Agent: ' . $userAgent . "\r\n",
                    'timeout' => $timeoutSeconds,
                ],
            ]);
            $response = @file_get_contents($url, false, $context);
            if ($response === false) {
                // not the URL: it holds the postcode, and a full Eircode identifies one address
                throw new KirbyRetrievalException('Error: Could not retrieve data from the BSBI database postcode API');
            }
            return $response;
        };
    }

    /**
     * Calls the API and returns its decoded payload.
     *
     * @param string $postcode the postcode to look up
     * @return mixed the decoded JSON payload
     * @throws KirbyRetrievalException if the call fails or the response is not valid JSON
     */
    public function fetch(string $postcode): mixed
    {
        $response = ($this->transport)(self::API_URL . '?postcode=' . urlencode($postcode));
        $data = json_decode($response, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new KirbyRetrievalException('Error: Failed to decode JSON response. ' . json_last_error_msg());
        }
        return $data;
    }

    /**
     * @param string $postcode the postcode to resolve
     * @return string[] the matching vice-county codes, possibly empty
     * @throws KirbyRetrievalException if the lookup could not be performed
     */
    public function getViceCountyCodes(string $postcode): array
    {
        $data = $this->fetch($postcode);
        if (!is_array($data) || !isset($data['directMatchVCCodes']) || !is_array($data['directMatchVCCodes'])) {
            return [];
        }
        $codes = [];
        foreach ($data['directMatchVCCodes'] as $code) {
            if (is_scalar($code)) {
                $code = trim((string) $code);
                if ($code !== '') {
                    $codes[] = $code;
                }
            }
        }
        return $codes;
    }

    public function locate(string $postcode): ?GeoLocation
    {
        $postcode = PostcodeFormat::normalise($postcode);
        if (!PostcodeFormat::isEircode($postcode)) {
            return null;
        }
        $data = $this->fetch($postcode);
        if (!is_array($data) || ($data['countryCode'] ?? '') !== 'IE') {
            return null;
        }
        $gridRef = is_string($data['matchGridRef'] ?? null) ? $data['matchGridRef'] : '';
        if (!GridReference::isValid($gridRef)) {
            return null;
        }
        [$lng, $lat] = GridReference::fromString($gridRef)->centre();
        return new GeoLocation($lat, $lng, GeoLocation::FROM_EIRCODE);
    }
}
