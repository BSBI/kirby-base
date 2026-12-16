<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\geo;

use BSBI\WebBase\geo\MapBounds;
use BSBI\WebBase\geo\MapTiles;
use BSBI\WebBase\Testing\KirbyTestEnvironment;
use PHPUnit\Framework\TestCase;

/**
 * The map settings every Leaflet map shares (kirby-base #102): the same values as
 * bsbi-web's maps/leaflet-tile-layers snippet and MapBounds.
 */
final class MapTilesTest extends TestCase
{
    public function testLeafletIsPinnedWithItsHashes(): void
    {
        $leaflet = (new MapTiles())->toArray()['leaflet'];
        self::assertSame('1.9.4', $leaflet['version']);
        self::assertStringContainsString('leaflet@1.9.4/dist/leaflet.js', $leaflet['js']);
        self::assertStringStartsWith('sha256-', $leaflet['jsIntegrity']);
        self::assertStringStartsWith('sha256-', $leaflet['cssIntegrity']);
    }

    public function testTheStreetsMapComesFirstThenSatellite(): void
    {
        $layers = (new MapTiles('pk.test'))->layers();
        self::assertSame([MapTiles::LAYER_MAP, MapTiles::LAYER_SATELLITE], array_column($layers, 'id'));
        self::assertSame('mapbox/streets-v11', $layers[0]['options']['id']);
        self::assertSame('pk.test', $layers[0]['options']['accessToken']);
        self::assertStringContainsString('World_Imagery', $layers[1]['url']);
    }

    public function testWithoutATokenThereIsNoMapboxLayer(): void
    {
        self::assertSame([MapTiles::LAYER_SATELLITE], array_column((new MapTiles())->layers(), 'id'));
    }

    public function testTheTokenComesFromTheMapsOptionElseBsbiWebsLocatorOption(): void
    {
        $own = KirbyTestEnvironment::boot('kirby-base-map-tiles', ['maps.mapboxToken' => 'pk.own', 'sylvainjule.locator.mapbox.token' => 'pk.locator']);
        self::assertSame('pk.own', MapTiles::fromOptions($own)->layers()[0]['options']['accessToken']);
        $locator = KirbyTestEnvironment::boot('kirby-base-map-tiles', ['sylvainjule.locator.mapbox.token' => 'pk.locator']);
        self::assertSame('pk.locator', MapTiles::fromOptions($locator)->layers()[0]['options']['accessToken']);
        $none = KirbyTestEnvironment::boot('kirby-base-map-tiles');
        self::assertCount(1, MapTiles::fromOptions($none)->layers());
    }

    public function testTheBoundsAreBsbiWebs(): void
    {
        $bounds = (new MapTiles())->toArray()['bounds'];
        self::assertSame([[49.0, -12.5], [61.0, 2.5]], $bounds[MapBounds::DEFAULT_AREA]);
        self::assertSame($bounds['Ireland'], $bounds['Iwerddon']);
    }
}
