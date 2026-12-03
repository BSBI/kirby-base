<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\IRecordRecordParser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The iRecord pull's two gates: the SSRF-guarding URL allowlist, and the
 * parse of the public record-details page. The fixture mirrors the real
 * page's structure (captured 2026-09-10, recorder scrubbed); the live-api
 * test re-parses the real page so markup drift is noticed rather than
 * silently returning empty fields forever.
 */
class IRecordRecordParserTest extends TestCase
{
    private function fixture(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/irecord/record-details.html');
    }

    public function testTheLoggedInLinkCanonicalisesToThePublicUrl(): void
    {
        $expected = 'https://irecord.org.uk/record-details/logged-out?occurrence_id=56127765';
        // The link students actually paste, from their own logged-in session.
        $this->assertSame($expected, IRecordRecordParser::canonicaliseUrl(
            'https://irecord.org.uk/record-details?occurrence_id=56127765'
        ));
        // The logged-out form still works, and http upgrades to https.
        $this->assertSame($expected, IRecordRecordParser::canonicaliseUrl($expected));
        $this->assertSame($expected, IRecordRecordParser::canonicaliseUrl(
            'http://irecord.org.uk/record-details?occurrence_id=56127765'
        ));
        // Extra query noise is dropped: only the occurrence id survives.
        $this->assertSame($expected, IRecordRecordParser::canonicaliseUrl(
            'https://irecord.org.uk/record-details?occurrence_id=56127765&utm_source=share'
        ));
        $this->assertNull(IRecordRecordParser::canonicaliseUrl('https://evil.example/record-details?occurrence_id=1'));
    }

    public function testViewUrlIsTheLoggedInRecordDetailsPage(): void
    {
        // Shown to students and tutors: the logged-in page, so anyone with an
        // iRecord session lands on the full record (higher-res photos, exact
        // location) rather than the blurred public one.
        $expected = 'https://irecord.org.uk/record-details?occurrence_id=56127765';
        $this->assertSame($expected, IRecordRecordParser::viewUrl($expected));
        $this->assertSame($expected, IRecordRecordParser::viewUrl(
            'https://irecord.org.uk/record-details/logged-out?occurrence_id=56127765'
        ));
        $this->assertSame($expected, IRecordRecordParser::viewUrl(
            'https://irecord.org.uk/record-details?occurrence_id=56127765&utm_source=share'
        ));
        $this->assertNull(IRecordRecordParser::viewUrl('https://evil.example/record-details?occurrence_id=1'));
        $this->assertNull(IRecordRecordParser::viewUrl(''));
    }

    public function testOnlyTheLoggedOutRecordDetailsUrlIsAllowed(): void
    {
        $this->assertTrue(IRecordRecordParser::isAllowedUrl(
            'https://irecord.org.uk/record-details/logged-out?occurrence_id=56127765'
        ));

        foreach (
            [
                                'https://evil.example/record-details/logged-out?occurrence_id=1',       // wrong host
                'https://irecord.org.uk.evil.example/record-details/logged-out?occurrence_id=1',
                'https://irecord.org.uk/some-other-page?occurrence_id=1',               // wrong path
                'https://irecord.org.uk/record-details/logged-out?occurrence_id=abc',   // non-numeric id
                'https://irecord.org.uk:8080/record-details/logged-out?occurrence_id=1', // non-standard port
                'https://user:pw@irecord.org.uk/record-details/logged-out?occurrence_id=1', // credentials
                'https://irecord.org.uk/record-details/logged-out',                     // no id
                'not a url',
                '',
            ] as $url
        ) {
            $this->assertFalse(IRecordRecordParser::isAllowedUrl($url), $url);
        }
    }

    public function testAnArrayOccurrenceIdIsNotARecordLink(): void
    {
        // parse_str() turns `occurrence_id[]=1` into an array; it used to be cast
        // to the string "Array", with a PHP warning, before being refused
        $url = 'https://irecord.org.uk/record-details/logged-out?occurrence_id[]=56127765';
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            $this->assertNull(IRecordRecordParser::occurrenceId($url));
            $this->assertFalse(IRecordRecordParser::isAllowedUrl($url));
            $this->assertNull(IRecordRecordParser::canonicaliseUrl($url));
        } finally {
            restore_error_handler();
        }
    }

    public function testParsesSpeciesDateSiteNameAndWarehouseImagesFromTheFixture(): void
    {
        $record = IRecordRecordParser::parse($this->fixture());

        $this->assertSame('Circaea lutetiana', $record['species']);
        $this->assertSame('2026-07-17', $record['date'], 'iRecord prints d/m/Y; the date input needs Y-m-d');
        $this->assertSame('Path above Lake Vrynwy', $record['siteName']);
        $this->assertSame(
            ['https://warehouse1.indicia.org.uk/upload/med-17/86/96/6a82f7b2f3daa7.04541614.jpeg'],
            $record['images'],
            'Only Indicia-warehouse images survive; site chrome and foreign hosts are dropped'
        );
    }

    public function testAbsentOrBrokenContentYieldsEmptyValuesNotErrors(): void
    {
        $empty = ['species' => '', 'date' => '', 'siteName' => '', 'images' => []];
        $this->assertSame($empty, IRecordRecordParser::parse(''));
        $this->assertSame($empty, IRecordRecordParser::parse('<p>not a record page</p>'));

        $badDate = str_replace('17/07/2026', 'sometime in July', $this->fixture());
        $this->assertSame('', IRecordRecordParser::parse($badDate)['date'], 'An unparseable date must come back empty, never wrong');
    }

    public function testImageAllowlistIsWarehouseUploadOnly(): void
    {
        $this->assertTrue(IRecordRecordParser::isAllowedImageUrl('https://warehouse1.indicia.org.uk/upload/a/b.jpeg'));
        $this->assertTrue(IRecordRecordParser::isAllowedImageUrl('https://warehouse.indicia.org.uk/upload/a/b.jpeg'));
        $this->assertFalse(IRecordRecordParser::isAllowedImageUrl('https://warehouse1.indicia.org.uk/other/a/b.jpeg'));
        $this->assertFalse(IRecordRecordParser::isAllowedImageUrl('https://warehouse1.indicia.org.uk.evil.example/upload/a.jpeg'));
        $this->assertFalse(IRecordRecordParser::isAllowedImageUrl('http://warehouse1.indicia.org.uk/upload/a.jpeg'));
    }

    public function testStoredImageGateAlsoAcceptsSameSiteUploads(): void
    {
        $this->assertTrue(IRecordRecordParser::isAllowedStoredImageUrl('/media/pages/x/4images-inline.jpeg'));
        $this->assertTrue(IRecordRecordParser::isAllowedStoredImageUrl('https://warehouse1.indicia.org.uk/upload/a.jpeg'));
        $this->assertFalse(IRecordRecordParser::isAllowedStoredImageUrl('//evil.example/a.jpeg'));
        $this->assertFalse(IRecordRecordParser::isAllowedStoredImageUrl('/media/../site/config/config.php'));
        $this->assertFalse(IRecordRecordParser::isAllowedStoredImageUrl('/media/%2e%2e/site/config.php'));
        $this->assertFalse(IRecordRecordParser::isAllowedStoredImageUrl('https://evil.example/a.jpeg'));
    }

    /**
     * The markup-drift alarm: parses the real public page. Run deliberately
     * with --include-live-api; excluded from normal runs and all gates.
     */
    #[Group('live-api')]
    public function testTheRealPageStillParses(): void
    {
        $html = (string)file_get_contents('https://irecord.org.uk/record-details/logged-out?occurrence_id=56127765');
        $this->assertNotSame('', $html, 'Could not fetch the live page');

        $record = IRecordRecordParser::parse($html);
        $this->assertNotSame('', $record['species'], 'Species no longer parses — iRecord markup has changed');
        $this->assertNotSame('', $record['date'], 'Date no longer parses — iRecord markup has changed');
        $this->assertNotSame('', $record['siteName'], 'Site name no longer parses — iRecord markup has changed');
    }
}
