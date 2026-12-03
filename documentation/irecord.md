# Reading an iRecord record from a pasted link

`IRecordRecordFetcher` turns a link someone pastes to their iRecord record into the
record's public details: species, date, site name and photos. It began in bsbi-capsella and
moved here so sites share one copy (bsbi-web #1029).

```php
$record = (new IRecordRecordFetcher())->fetch($pastedLink);
// null: not an iRecord record link. Throws RuntimeException if iRecord can't be reached.
// ['occurrenceId', 'viewUrl', 'species', 'date' (YYYY-MM-DD), 'siteName', 'images' => [...]]
```

- **Safe to fetch:** the pasted text is never fetched. `IRecordRecordParser::canonicaliseUrl()`
  takes only the numeric occurrence ID, after checking the host, path, port and that there are
  no credentials. It then builds the public, logged-out page address and fetches that.
- **No location:** the public page blurs where the record was made, so no grid reference is
  read.
- **Photos:** only images on the Indicia warehouse's upload path are kept
  (`isAllowedImageUrl()`).
- **`viewUrl`:** the logged-in record page, to link people to. Anyone signed in to iRecord sees
  the full record there.

## When iRecord changes its page

The parser reads HTML, so a change to iRecord's page can break it.
- **The saved page:** `tests/fixtures/irecord/record-details.html` pins the shape the parser
  expects.
- **The live check:** `IRecordRecordParserTest::testTheRealPageStillParses` parses a real
  record. It's in the `live-api` group, which `phpunit.xml` leaves out of normal runs; run it
  with `vendor/bin/phpunit --group live-api`.
