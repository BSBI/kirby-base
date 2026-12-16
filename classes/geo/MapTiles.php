<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

use Kirby\Cms\App;

/**
 * The data behind every Leaflet map: the Leaflet version and its SRI hashes, and the
 * tile layers (kirby-base #102, from bsbi-web's maps/leaflet-tile-layers snippet).
 *
 * Data rather than markup, so a front-end snippet and a Panel component can both use
 * it. Layers: Mapbox streets as the default, then Esri satellite imagery. The Mapbox
 * token is the `maps.mapboxToken` option, falling back to bsbi-web's existing
 * `sylvainjule.locator.mapbox.token`; with neither, Mapbox is left out.
 */
final readonly class MapTiles
{
    public const string LEAFLET_VERSION = '1.9.4';
    public const string LEAFLET_CSS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
    public const string LEAFLET_CSS_INTEGRITY = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';
    public const string LEAFLET_JS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    public const string LEAFLET_JS_INTEGRITY = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';

    public const string LAYER_MAP = 'map';
    public const string LAYER_SATELLITE = 'satellite';

    public function __construct(private string $mapboxToken = '')
    {
    }

    /** The token from the site's options: `maps.mapboxToken`, else bsbi-web's locator option. */
    public static function fromOptions(App $kirby): self
    {
        foreach (['maps.mapboxToken', 'sylvainjule.locator.mapbox.token'] as $option) {
            $token = $kirby->option($option);
            if (is_string($token) && trim($token) !== '') {
                return new self(trim($token));
            }
        }
        return new self();
    }

    /**
     * The tile layers, default first: each with an id (LAYER_ constants), an English
     * label for the site to translate, the URL template and Leaflet's tileLayer options.
     *
     * @return list<array{id: string, label: string, url: string, options: array<string, string|int>}>
     */
    public function layers(): array
    {
        $layers = [];
        if ($this->mapboxToken !== '') {
            $layers[] = [
                'id' => self::LAYER_MAP,
                'label' => 'Map',
                'url' => 'https://api.mapbox.com/styles/v1/{id}/tiles/{z}/{x}/{y}?access_token={accessToken}',
                'options' => [
                    'attribution' => 'Map data &copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
                    'id' => 'mapbox/streets-v11',
                    'tileSize' => 512,
                    'zoomOffset' => -1,
                    'accessToken' => $this->mapboxToken,
                ],
            ];
        }
        $layers[] = [
            'id' => self::LAYER_SATELLITE,
            'label' => 'Satellite',
            'url' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
            'options' => [
                'attribution' => 'Tiles &copy; Esri',
                'maxZoom' => 18,
            ],
        ];
        return $layers;
    }

    /**
     * Everything a page or Panel component needs to load Leaflet and its layers.
     *
     * @return array{leaflet: array{version: string, css: string, cssIntegrity: string, js: string, jsIntegrity: string}, layers: list<array{id: string, label: string, url: string, options: array<string, string|int>}>, bounds: array<string, array<int, array<int, float>>>}
     */
    public function toArray(): array
    {
        return [
            'leaflet' => [
                'version' => self::LEAFLET_VERSION,
                'css' => self::LEAFLET_CSS,
                'cssIntegrity' => self::LEAFLET_CSS_INTEGRITY,
                'js' => self::LEAFLET_JS,
                'jsIntegrity' => self::LEAFLET_JS_INTEGRITY,
            ],
            'layers' => $this->layers(),
            'bounds' => MapBounds::getBounds(),
        ];
    }
}
