<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use BSBI\WebBase\helpers\KirbyRetrievalException;
use Closure;
use Kirby\Http\Remote;

/**
 * A UK postcode's location from postcodes.io: Great Britain and Northern Ireland
 * (kirby-base #102; the same call as KirbyBaseHelper::getLatLngFromPostcodesIO, as
 * a service). Anything not shaped like a UK postcode is answered null without a call.
 */
final readonly class PostcodesIoLocator implements PostcodeLocator
{
    private const string URL = 'https://api.postcodes.io/postcodes/';

    /** @var Closure(string): array{int, string} */
    private Closure $transport;

    /**
     * @param int $timeoutSeconds how long to wait for postcodes.io
     * @param (Closure(string): array{int, string})|null $transport given the URL, the HTTP
     *        status and body; throws when it can't connect. Defaults to Kirby's Remote,
     *        injectable for tests
     */
    public function __construct(int $timeoutSeconds = 5, ?Closure $transport = null, string $userAgent = 'BSBI Web/1.0')
    {
        $this->transport = $transport ?? static function (string $url) use ($timeoutSeconds, $userAgent): array {
            $response = Remote::request($url, [
                'method'  => 'GET',
                'headers' => ['User-Agent' => $userAgent],
                'timeout' => $timeoutSeconds,
            ]);
            return [(int) $response->code(), (string) $response->content()];
        };
    }

    public function locate(string $postcode): ?GeoLocation
    {
        $postcode = PostcodeFormat::normalise($postcode);
        if (!PostcodeFormat::isValid($postcode) || PostcodeFormat::isEircode($postcode)) {
            return null;
        }
        try {
            [$code, $body] = ($this->transport)(self::URL . rawurlencode($postcode));
        } catch (\Throwable $e) {
            throw new KirbyRetrievalException('postcodes.io could not be reached: ' . $e->getMessage());
        }
        if ($code === 404) {
            return null;
        }
        $data = json_decode($body, true);
        if ($code !== 200 || !is_array($data)) {
            throw new KirbyRetrievalException('postcodes.io answered HTTP ' . $code);
        }
        $result = is_array($data['result'] ?? null) ? $data['result'] : [];
        $lat = $result['latitude'] ?? null;
        $lng = $result['longitude'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }
        return new GeoLocation((float) $lat, (float) $lng, GeoLocation::FROM_POSTCODES_IO);
    }
}
