# Geography: grid references, postcodes and maps

The `BSBI\WebBase\geo\` classes are shared geography for BSBI sites (#102). They were written in bsbi-web and moved here for capsella. **They are additive**: nothing existing changed. `GeoHelper` and `KirbyBaseHelper::getLatLngFromPostcodesIO()` work as before, so a site can take this release and keep its own copies, switching one call site at a time.

## Grid references to WGS84

| Class | For |
|---|---|
| `GridProjection` | The maths: the British National Grid (OSGB36), the Irish Grid, and the Channel Islands (`WA`/`WV`, UTM 30 on ED50), each Helmert-shifted to WGS84. Accurate to a few metres. |
| `GridReference` | A reference of any precision, `SJ` to `SJ4811020345`: `grid`, `precisionMetres`, `southWest()`, and `centre()` as `[lng, lat]`. |
| `TetradGeometry` | A tetrad (`S84J`): its ring, closed and GeoJSON order, and its centre. Checked against every square in a Local Change checklist export. |
| `MonadGeometry` | A monad (`SJ4810`), the same way. |

Coordinates come out as `[longitude, latitude]`, GeoJSON's order. `GeoHelper`'s grid methods give `[latitude, longitude]`, the south-west corner, and have no Channel Islands. A later change may have them delegate here.

## Postcode or Eircode to a location

```php
$location = ChainedPostcodeLocator::standard()->locate('T12 Y337');
// GeoLocation { lat, lng, source: 'eircode' }, or null
```

- `PostcodesIoLocator` handles UK postcodes, including Northern Ireland.
- `BsbiDatabasePostcodeLookup` handles Eircodes. It asks `https://database.bsbi.org/api/postcodevc.php`, takes the answer's `matchGridRef` when `countryCode` is `IE`, and uses that square's centre.
- `ChainedPostcodeLocator::standard()` asks postcodes.io first, then the database. This is bsbi-web's `getLatLngForPostcode()` chain.
- `PostcodeFormat` checks a string's shape before anything is sent, so anything else gets null without a call.
- **Not found and unavailable are different answers.** `locate()` returns null when the service has no location, and throws `KirbyRetrievalException` when it couldn't be asked. Cache only the nulls, never an outage.
- **A full Eircode identifies one address.** It goes only to BSBI's own server. A caller that keeps answers should key them on something coarser, or keep them for the request only.
- Each class takes a transport closure, so tests use a stand-in and nothing calls out.

The same `BsbiDatabasePostcodeLookup` answers vice counties (`getViceCountyCodes()`, the `PostcodeViceCountyLookup` interface). `CachingPostcodeLookup` memoises those, as bsbi-web's member audit does.

## Map settings

`MapTiles::fromOptions($kirby)->toArray()` gives a page, or a Panel component, everything a Leaflet map needs:
- Leaflet 1.9.4's URLs and SRI hashes.
- The tile layers, default first: Mapbox streets, then Esri satellite. Each comes with an English label for the site to translate.
- `MapBounds`: the UK (which takes in Ireland), the nations, and the Channel Islands, with the Welsh names.

The Mapbox token is the `maps.mapboxToken` option, falling back to `sylvainjule.locator.mapbox.token`, which bsbi-web already sets. Keep it in a gitignored config file. Without a token, the Mapbox layer is left out.
