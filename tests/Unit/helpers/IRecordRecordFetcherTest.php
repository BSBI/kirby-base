<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\IRecordRecordFetcher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for IRecordRecordFetcher: a pasted iRecord record link to the record's
 * public details. Only the public page built from the occurrence ID is ever
 * fetched, never the pasted text.
 */
final class IRecordRecordFetcherTest extends TestCase
{
    /** @var list<string> */
    private array $fetched = [];

    private function fetcher(?string $page): IRecordRecordFetcher
    {
        return new IRecordRecordFetcher(function (string $url) use ($page): ?string {
            $this->fetched[] = $url;
            return $page;
        });
    }

    private static function page(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/irecord/record-details.html');
    }

    public function testFetchesThePublicPageAndReadsTheRecord(): void
    {
        $record = $this->fetcher(self::page())->fetch('https://irecord.org.uk/record-details?occurrence_id=56127765');

        self::assertSame(['https://irecord.org.uk/record-details/logged-out?occurrence_id=56127765'], $this->fetched);
        self::assertNotNull($record);
        self::assertSame('56127765', $record['occurrenceId']);
        self::assertSame('https://irecord.org.uk/record-details?occurrence_id=56127765', $record['viewUrl']);
        self::assertSame('Circaea lutetiana', $record['species']);
        self::assertSame('2026-07-17', $record['date']);
        self::assertStringStartsWith('https://warehouse1.indicia.org.uk/upload/', $record['images'][0]);
    }

    public function testAnythingButAnIRecordRecordLinkIsNotFetched(): void
    {
        $fetcher = $this->fetcher(self::page());

        foreach (['https://evil.example/record-details?occurrence_id=1', 'not a link', 'https://irecord.org.uk/elsewhere?occurrence_id=1'] as $link) {
            self::assertNull($fetcher->fetch($link));
        }
        self::assertSame([], $this->fetched);
    }

    public function testAnUnreachablePageIsAnError(): void
    {
        $this->expectException(RuntimeException::class);

        $this->fetcher(null)->fetch('https://irecord.org.uk/record-details?occurrence_id=56127765');
    }
}
