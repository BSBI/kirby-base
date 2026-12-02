<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use InvalidArgumentException;

/**
 * The organisation that publishes a site, read from the 'publisher' config
 * option and written as a schema.org Organization.
 *
 * Search engines and AI tools use this to credit the organisation behind a
 * page. Every site run by the same organisation should configure the same
 * `id`, so they are recognised as one publisher. See
 * documentation/attribution.md.
 *
 *     'publisher' => [
 *         'id'            => 'https://bsbi.org/#organization', // default: url + '/#organization'
 *         'name'          => 'Botanical Society of Britain and Ireland',
 *         'alternateName' => 'BSBI',
 *         'url'           => 'https://bsbi.org',
 *         'logo'          => 'https://…/logo.svg',
 *         'sameAs'        => ['https://www.instagram.com/…'],   // official profiles
 *         'identifiers'   => ['Registered charity number (England and Wales)' => '1152954'],
 *     ],
 */
final readonly class PublisherIdentity
{
    /**
     * @param string $id the organisation's stable identifier
     * @param string $name its full name
     * @param string $alternateName a short name or acronym ('' for none)
     * @param string $url its main website
     * @param string $logo absolute URL of its logo ('' for none)
     * @param list<string> $sameAs its official profiles elsewhere
     * @param array<string, string> $identifiers registration numbers, by what they are
     */
    private function __construct(
        private string $id,
        private string $name,
        private string $alternateName,
        private string $url,
        private string $logo,
        private array $sameAs,
        private array $identifiers,
    ) {
    }

    /**
     * Read the publisher from the 'publisher' config option.
     *
     * @param mixed $config the option value
     * @return self|null null when no publisher is configured
     * @throws InvalidArgumentException if the config is present but not valid
     */
    public static function fromConfig(mixed $config): ?self
    {
        if ($config === null || $config === []) {
            return null;
        }
        if (!is_array($config)) {
            throw new InvalidArgumentException('publisher must be an array');
        }

        $name = self::text($config, 'name');
        if ($name === '') {
            throw new InvalidArgumentException('publisher.name is required');
        }
        $url = self::absoluteUrl(self::text($config, 'url'), 'publisher.url');
        $id = self::text($config, 'id');
        $logo = self::text($config, 'logo');

        $sameAs = $config['sameAs'] ?? [];
        if (!is_array($sameAs) || !array_is_list($sameAs)) {
            throw new InvalidArgumentException('publisher.sameAs must be a list of URLs');
        }
        $checkedSameAs = [];
        foreach ($sameAs as $profile) {
            $checkedSameAs[] = self::absoluteUrl(is_string($profile) ? $profile : '', 'publisher.sameAs');
        }

        $identifiers = $config['identifiers'] ?? [];
        if (!is_array($identifiers)) {
            throw new InvalidArgumentException('publisher.identifiers must map a description to a value');
        }
        $checkedIdentifiers = [];
        foreach ($identifiers as $label => $value) {
            if (!is_string($label) || !is_scalar($value) || trim((string)$value) === '') {
                throw new InvalidArgumentException(
                    "publisher.identifiers must map a description to a value, e.g. ['Charity number' => '123']"
                );
            }
            $checkedIdentifiers[$label] = trim((string)$value);
        }

        return new self(
            $id !== '' ? self::absoluteUrl($id, 'publisher.id') : rtrim($url, '/') . '/#organization',
            $name,
            self::text($config, 'alternateName'),
            $url,
            $logo !== '' ? self::absoluteUrl($logo, 'publisher.logo') : '',
            $checkedSameAs,
            $checkedIdentifiers,
        );
    }

    /**
     * The full Organization node.
     *
     * @return array<string, mixed>
     */
    public function toJsonLd(): array
    {
        $jsonLd = ['@type' => 'Organization', '@id' => $this->id, 'name' => $this->name];
        if ($this->alternateName !== '') {
            $jsonLd['alternateName'] = $this->alternateName;
        }
        $jsonLd['url'] = $this->url;
        if ($this->logo !== '') {
            $jsonLd['logo'] = $this->logo;
        }
        if ($this->sameAs !== []) {
            $jsonLd['sameAs'] = $this->sameAs;
        }
        if ($this->identifiers !== []) {
            $jsonLd['identifier'] = [];
            foreach ($this->identifiers as $label => $value) {
                $jsonLd['identifier'][] = ['@type' => 'PropertyValue', 'propertyID' => $label, 'value' => $value];
            }
        }
        return $jsonLd;
    }

    /**
     * A reference to the Organization node, for other nodes to point at.
     *
     * @return array{'@id': string}
     */
    public function reference(): array
    {
        return ['@id' => $this->id];
    }

    /**
     * @param array<mixed> $config
     * @param string $key
     * @return string the trimmed value, or '' if missing
     * @throws InvalidArgumentException if the value is not a string
     */
    private static function text(array $config, string $key): string
    {
        $value = $config[$key] ?? '';
        if (!is_string($value)) {
            throw new InvalidArgumentException("publisher.{$key} must be text");
        }
        return trim($value);
    }

    /**
     * @param string $url
     * @param string $context
     * @return string
     * @throws InvalidArgumentException if the value is not an absolute http(s) URL
     */
    private static function absoluteUrl(string $url, string $context): string
    {
        if (preg_match('#^https?://[^\s/]+#', $url) !== 1) {
            throw new InvalidArgumentException("{$context} must be an absolute URL starting https://");
        }
        return $url;
    }
}
