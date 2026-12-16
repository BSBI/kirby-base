<?php

declare(strict_types=1);

namespace BSBI\WebBase\geo;

/**
 * The shapes of a UK postcode and an Irish Eircode, checked before anything is
 * sent to a postcode service (from bsbi-web's PlantsInGridRefPage::isValidPostcode;
 * kirby-base #102).
 */
final class PostcodeFormat
{
    private const string UK = '[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}';
    private const string EIRCODE = '[A-Z]\d[\dW] ?[A-Z\d]{4}';

    /** A UK postcode or an Eircode, with or without the single space, in any case. */
    public static function isValid(string $postcode): bool
    {
        return preg_match('/^(?:' . self::UK . '|' . self::EIRCODE . ')$/iD', $postcode) === 1;
    }

    /** An Irish Eircode: a routing key (letter, digit, digit or W) and four characters. */
    public static function isEircode(string $postcode): bool
    {
        return preg_match('/^' . self::EIRCODE . '$/iD', $postcode) === 1
            && preg_match('/^' . self::UK . '$/iD', $postcode) !== 1;
    }

    /** Upper case, trimmed, inner spaces collapsed to one. */
    public static function normalise(string $postcode): string
    {
        return strtoupper(trim(preg_replace('/\s+/', ' ', $postcode) ?? $postcode));
    }
}
