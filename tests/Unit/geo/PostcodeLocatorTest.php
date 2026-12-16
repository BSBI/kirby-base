<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\geo;

use BSBI\WebBase\geo\BsbiDatabasePostcodeLookup;
use BSBI\WebBase\geo\ChainedPostcodeLocator;
use BSBI\WebBase\geo\GeoLocation;
use BSBI\WebBase\geo\PostcodeFormat;
use BSBI\WebBase\geo\PostcodesIoLocator;
use BSBI\WebBase\helpers\KirbyRetrievalException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Postcode and Eircode to a location (kirby-base #102), as bsbi-web's
 * getLatLngForPostcode() does it: postcodes.io for the UK, then the BSBI database's
 * grid reference for an Eircode. Every service is a stand-in: nothing here calls out.
 */
final class PostcodeLocatorTest extends TestCase
{
    /** @return array<string, array{string, bool, bool}> */
    public static function shapes(): array
    {
        return [
            'UK' => ['SY23 3DA', true, false],
            'UK, no space, lower case' => ['sy233da', true, false],
            'Northern Ireland' => ['BT1 1AA', true, false],
            'London' => ['SW1A 1AA', true, false],
            'Eircode' => ['D02 X285', true, true],
            'Eircode, no space' => ['A65F4E2', true, true],
            'Eircode, D6W' => ['D6W 1234', true, true],
            'French' => ['75008', false, false],
            'empty' => ['', false, false],
            'trailing newline' => ["SY23 3DA\n", false, false],
            'a URL' => ['SY23/../x', false, false],
        ];
    }

    #[DataProvider('shapes')]
    public function testShapesAreCheckedBeforeAnythingIsSent(string $postcode, bool $valid, bool $eircode): void
    {
        self::assertSame($valid, PostcodeFormat::isValid($postcode));
        self::assertSame($eircode, PostcodeFormat::isEircode($postcode));
    }

    public function testPostcodesIoGivesAUkLocation(): void
    {
        $asked = [];
        $locator = new PostcodesIoLocator(transport: static function (string $url) use (&$asked): array {
            $asked[] = $url;
            return [200, (string) json_encode(['status' => 200, 'result' => ['latitude' => 52.41, 'longitude' => -4.08]])];
        });

        $location = $locator->locate(' sy23  3da ');

        self::assertEquals(new GeoLocation(52.41, -4.08, GeoLocation::FROM_POSTCODES_IO), $location);
        self::assertSame(['https://api.postcodes.io/postcodes/SY23%203DA'], $asked);
    }

    public function testPostcodesIoAnswersNullForUnknownPostcodesAndEircodesWithoutBeingAsked(): void
    {
        $calls = 0;
        $locator = new PostcodesIoLocator(transport: static function () use (&$calls): array {
            $calls++;
            return [404, '{"status":404,"error":"Postcode not found"}'];
        });

        self::assertNull($locator->locate('ZZ99 9ZZ'));
        self::assertNull($locator->locate('D02 X285'), 'an Eircode is not postcodes.io\'s');
        self::assertNull($locator->locate('not a postcode'));
        self::assertSame(1, $calls);
    }

    public function testPostcodesIoBeingDownIsAFailureNotANotFound(): void
    {
        $locator = new PostcodesIoLocator(transport: static fn (): array => [503, 'down']);
        $this->expectException(KirbyRetrievalException::class);
        $locator->locate('SY23 3DA');
    }

    public function testAnEircodeIsTheCentreOfTheDatabasesIrishGridReference(): void
    {
        $asked = [];
        $lookup = new BsbiDatabasePostcodeLookup(transport: static function (string $url) use (&$asked): string {
            $asked[] = $url;
            return (string) json_encode(['countryCode' => 'IE', 'matchGridRef' => 'W65977114', 'directMatchVCCodes' => ['H4']]);
        });

        $location = $lookup->locate('t12 y337');

        self::assertNotNull($location);
        self::assertSame(GeoLocation::FROM_EIRCODE, $location->source);
        self::assertEqualsWithDelta(51.89, $location->lat, 0.02);
        self::assertEqualsWithDelta(-8.47, $location->lng, 0.05);
        self::assertSame(['https://database.bsbi.org/api/postcodevc.php?postcode=T12+Y337'], $asked);
    }

    public function testTheDatabaseLocatesEircodesOnly(): void
    {
        $calls = 0;
        $lookup = new BsbiDatabasePostcodeLookup(transport: static function () use (&$calls): string {
            $calls++;
            return (string) json_encode(['countryCode' => 'GB', 'matchGridRef' => 'SN5881']);
        });

        self::assertNull($lookup->locate('SY23 3DA'), 'UK postcodes are postcodes.io\'s');
        self::assertSame(0, $calls);
        self::assertNull($lookup->locate('D02 X285'), 'an answer that isn\'t IE');
        $bad = new BsbiDatabasePostcodeLookup(transport: static fn (): string => '{"countryCode":"IE","matchGridRef":"nonsense"}');
        self::assertNull($bad->locate('D02 X285'), 'a grid reference that can\'t be placed');
    }

    public function testTheDatabasesViceCountiesAreAsBefore(): void
    {
        $lookup = new BsbiDatabasePostcodeLookup(transport: static fn (): string => '{"directMatchVCCodes":["17", " ", 18]}');
        self::assertSame(['17', '18'], $lookup->getViceCountyCodes('GU1 1AA'));
        $none = new BsbiDatabasePostcodeLookup(transport: static fn (): string => '{}');
        self::assertSame([], $none->getViceCountyCodes('75008'));
        $broken = new BsbiDatabasePostcodeLookup(transport: static fn (): string => '<html>');
        $this->expectException(KirbyRetrievalException::class);
        $broken->getViceCountyCodes('GU1 1AA');
    }

    public function testTheChainTriesPostcodesIoThenTheDatabase(): void
    {
        $chain = new ChainedPostcodeLocator(
            new PostcodesIoLocator(transport: static fn (): array => [200, '{"status":200,"result":{"latitude":52.41,"longitude":-4.08}}']),
            new BsbiDatabasePostcodeLookup(transport: static fn (): string => '{"countryCode":"IE","matchGridRef":"W65977114"}'),
        );

        self::assertSame(GeoLocation::FROM_POSTCODES_IO, $chain->locate('SY23 3DA')?->source);
        self::assertSame(GeoLocation::FROM_EIRCODE, $chain->locate('T12 Y337')?->source);
        self::assertNull($chain->locate('75008'));
    }

    public function testAnOutageIsThrownWhenNothingElseFoundIt(): void
    {
        $chain = new ChainedPostcodeLocator(
            new PostcodesIoLocator(transport: static fn (): array => [404, '{}']),
            new BsbiDatabasePostcodeLookup(transport: static fn (): string => throw new KirbyRetrievalException('down')),
        );
        self::assertNull($chain->locate('ZZ99 9ZZ'), 'a UK postcode postcodes.io doesn\'t know: the database isn\'t asked');
        $this->expectException(KirbyRetrievalException::class);
        $chain->locate('D02 X285');
    }

    public function testAnOutageOfOneServiceDoesNotHideTheOthersAnswer(): void
    {
        $chain = new ChainedPostcodeLocator(
            new PostcodesIoLocator(transport: static fn (): array => throw new \RuntimeException('no network')),
            new BsbiDatabasePostcodeLookup(transport: static fn (): string => '{"countryCode":"IE","matchGridRef":"W65977114"}'),
        );
        self::assertSame(GeoLocation::FROM_EIRCODE, $chain->locate('T12 Y337')?->source);
    }
}
