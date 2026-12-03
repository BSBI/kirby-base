<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use Closure;
use Kirby\Http\Remote;
use RuntimeException;

/**
 * Reads an iRecord record from a pasted link: builds the public, logged-out
 * page address from the record's occurrence ID (IRecordRecordParser), fetches
 * only that, and parses the species, date, site name and photos.
 *
 * The pasted text itself is never fetched, so it can't be pointed at another
 * host or path. The public page blurs the location, so no grid reference is
 * read.
 */
final readonly class IRecordRecordFetcher
{
    private const int TIMEOUT_SECONDS = 10;

    /** @var Closure(string): ?string */
    private Closure $transport;

    /**
     * @param Closure(string): ?string|null $transport given the public page URL, its HTML, or
     *        null if it can't be fetched; defaults to Kirby's Remote, injectable for tests
     */
    public function __construct(?Closure $transport = null)
    {
        $this->transport = $transport ?? static function (string $url): ?string {
            try {
                $response = Remote::get($url, ['timeout' => self::TIMEOUT_SECONDS]);
            } catch (\Throwable) {
                return null;
            }
            return $response->code() === 200 ? $response->content() : null;
        };
    }

    /**
     * @param string $link the pasted record link
     * @return array{occurrenceId: string, viewUrl: string, species: string, date: string,
     *     siteName: string, images: list<string>}|null null when it isn't an iRecord record link
     * @throws RuntimeException if iRecord can't be reached
     */
    public function fetch(string $link): ?array
    {
        $publicUrl = IRecordRecordParser::canonicaliseUrl($link);
        $viewUrl = IRecordRecordParser::viewUrl($link);
        if ($publicUrl === null || $viewUrl === null) {
            return null;
        }
        $html = ($this->transport)($publicUrl);
        if ($html === null) {
            throw new RuntimeException('iRecord could not be reached');
        }
        $record = IRecordRecordParser::parse($html);
        return [
            'occurrenceId' => (string)substr($publicUrl, (int)strrpos($publicUrl, '=') + 1),
            'viewUrl'      => $viewUrl,
            'species'      => $record['species'],
            'date'         => $record['date'],
            'siteName'     => $record['siteName'],
            'images'       => array_values($record['images']),
        ];
    }
}
