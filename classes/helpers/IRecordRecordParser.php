<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use DOMDocument;
use DOMXPath;

/**
 * URL validation and HTML parsing for public iRecord record-details pages.
 *
 * The logged-out page carries the species (page heading "Record of <name>"),
 * a dt/dd list (Date, Site name, …) and photos hosted on the Indicia
 * warehouse. It deliberately does NOT expose the grid reference — location is
 * blurred to a map square — so the parser never returns one; the student
 * types their own. Scrapers rot: the shape here is pinned by a fixture test,
 * and a live-api-grouped contract test alerts when iRecord's markup changes.
 *
 * Deliberately Kirby-free so it is unit-testable by construction.
 */
final class IRecordRecordParser
{
    /**
     * Reduces a student-pasted iRecord record link to the canonical public
     * logged-out URL, or null when it is not an iRecord record link at all.
     *
     * Students paste the link from their own logged-in session
     * (/record-details?occurrence_id=…); the logged-out form works too. The
     * occurrence id is extracted and the public URL CONSTRUCTED — the pasted
     * string itself is never fetched, which is the whole SSRF gate: no
     * foreign host, no credentials, no non-standard port, no other path can
     * survive into the request.
     *
     * @param string $url the student-pasted URL
     * @return string|null the canonical logged-out URL to fetch
     */
    public static function canonicaliseUrl(string $url): ?string
    {
        $occurrenceId = self::occurrenceId($url);

        return $occurrenceId === null
            ? null
            : 'https://irecord.org.uk/record-details/logged-out?occurrence_id=' . $occurrenceId;
    }

    /**
     * The record link to show people: the logged-in record-details page, so
     * anyone with an iRecord session lands on the full record (higher-res
     * photos, exact location) rather than the blurred public one. Built from
     * the occurrence id like canonicaliseUrl, never echoed from the input.
     *
     * @param string $url the stored student-pasted URL
     * @return string|null null when it is not an iRecord record link
     */
    public static function viewUrl(string $url): ?string
    {
        $occurrenceId = self::occurrenceId($url);

        return $occurrenceId === null
            ? null
            : 'https://irecord.org.uk/record-details?occurrence_id=' . $occurrenceId;
    }

    /**
     * Extracts the occurrence id from a pasted iRecord record link, applying
     * the full allowlist (host, path, port, no credentials).
     *
     * @param string $url the student-pasted URL
     * @return string|null the numeric occurrence id
     */
    public static function occurrenceId(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        // `?occurrence_id[]=1` parses to an array; that is not a record link
        $occurrenceId = $query['occurrence_id'] ?? '';
        if (!is_string($occurrenceId)) {
            return null;
        }
        $isRecordLink = in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            && ($parts['host'] ?? '') === 'irecord.org.uk'
            && !isset($parts['user']) && !isset($parts['pass'])
            && in_array($parts['port'] ?? 443, [443, 80], true)
            && in_array($parts['path'] ?? '', ['/record-details', '/record-details/logged-out'], true)
            && preg_match('/^\d{1,12}$/', $occurrenceId) === 1;

        return $isRecordLink ? $occurrenceId : null;
    }

    /**
     * Whether a stored URL is an iRecord record link safe to render as one.
     *
     * @param string $url the student-pasted URL
     * @return bool
     */
    public static function isAllowedUrl(string $url): bool
    {
        return self::canonicaliseUrl($url) !== null;
    }

    /**
     * Extracts the record's public details from the page HTML.
     *
     * @param string $html the fetched page
     * @return array{species: string, date: string, siteName: string, images: string[]}
     *     date is reformatted to YYYY-MM-DD (a native date input's value);
     *     every value is '' / [] when not found — the caller treats absence
     *     as "leave the field for the student", never as an error
     */
    public static function parse(string $html): array
    {
        $result = ['species' => '', 'date' => '', 'siteName' => '', 'images' => []];
        if (trim($html) === '') {
            return $result;
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);

        // Species: the page heading "Record of <species>" (title as fallback).
        foreach (['//h1', '//title'] as $query) {
            $nodes = $xpath->query($query);
            $node = $nodes !== false ? $nodes->item(0) : null;
            $text = $node instanceof \DOMNode ? trim($node->textContent) : '';
            if (preg_match('/Record of\s+(.+?)(\s*\|.*)?$/', $text, $matches)) {
                $result['species'] = trim($matches[1]);
                break;
            }
        }

        // The dt/dd details list.
        $terms = $xpath->query('//dt');
        if ($terms !== false) {
            foreach ($terms as $term) {
                if (!$term instanceof \DOMNode) {
                    continue;
                }
                $value = '';
                $sibling = $term->nextSibling;
                while ($sibling !== null && $sibling->nodeName !== 'dd') {
                    $sibling = $sibling->nextSibling;
                }
                if ($sibling !== null) {
                    $value = trim($sibling->textContent);
                }
                $label = strtolower(trim($term->textContent));
                if ($label === 'date') {
                    $result['date'] = self::toDateInputValue($value);
                } elseif ($label === 'site name') {
                    $result['siteName'] = $value;
                }
            }
        }

        // Photos: hosted on the Indicia warehouse, never on irecord.org.uk.
        $images = $xpath->query('//img/@src');
        if ($images !== false) {
            foreach ($images as $src) {
                $url = trim($src->nodeValue ?? '');
                if (self::isAllowedImageUrl($url) && !in_array($url, $result['images'], true)) {
                    $result['images'][] = $url;
                }
            }
        }

        return $result;
    }

    /**
     * Whether an image URL is on the Indicia warehouse upload path — the only
     * host record photos live on, and the only host the platform will render.
     *
     * @param string $url
     * @return bool
     */
    public static function isAllowedImageUrl(string $url): bool
    {
        return preg_match('#^https://warehouse\d*\.indicia\.org\.uk/upload/#', $url) === 1;
    }

    /**
     * Whether a STORED record-photo URL may render: the Indicia warehouse
     * (iRecord fetches) or a same-site relative path (manual uploads through
     * the question-form-image-upload route, which returns exactly that — the
     * one write path the S3 move will swap out). The stored list is
     * student-posted, so this is the render gate.
     *
     * @param string $url
     * @return bool
     */
    public static function isAllowedStoredImageUrl(string $url): bool
    {
        return self::isAllowedImageUrl($url)
            || (str_starts_with($url, '/')
                && !str_starts_with($url, '//')
                && !str_contains($url, '..')
                // Server-generated upload paths never carry percent-encoding;
                // rejecting it wholesale closes encoded-traversal variants.
                && !str_contains($url, '%'));
    }

    /**
     * "17/07/2026" (as iRecord prints it) → "2026-07-17" for a date input.
     * Anything unrecognised comes back '' rather than wrong.
     *
     * @param string $value
     * @return string
     */
    private static function toDateInputValue(string $value): string
    {
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', trim($value), $matches)
            && checkdate((int)$matches[2], (int)$matches[1], (int)$matches[3])
        ) {
            return sprintf('%04d-%02d-%02d', $matches[3], $matches[2], $matches[1]);
        }
        return '';
    }
}
