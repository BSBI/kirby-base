<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\PublisherIdentity;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PublisherIdentity: the organisation that publishes a site, read
 * from the 'publisher' config option and written as schema.org JSON-LD.
 */
final class PublisherIdentityTest extends TestCase
{
    /** @var array<string, mixed> */
    private const array CONFIG = [
        'id'            => 'https://bsbi.org/#organization',
        'name'          => 'Botanical Society of Britain and Ireland',
        'alternateName' => 'BSBI',
        'url'           => 'https://bsbi.org',
        'logo'          => 'https://docs.bsbi.org/assets/images/BSBI-long-colour.svg',
        'sameAs'        => ['https://www.instagram.com/bsbibotany/'],
        'identifiers'   => ['Registered charity number (England and Wales)' => '1152954'],
    ];

    public function testNoConfigMeansNoPublisher(): void
    {
        self::assertNull(PublisherIdentity::fromConfig(null));
        self::assertNull(PublisherIdentity::fromConfig([]));
    }

    public function testWritesAnOrganizationWithEveryConfiguredProperty(): void
    {
        $jsonLd = PublisherIdentity::fromConfig(self::CONFIG)?->toJsonLd();

        self::assertSame([
            '@type'         => 'Organization',
            '@id'           => 'https://bsbi.org/#organization',
            'name'          => 'Botanical Society of Britain and Ireland',
            'alternateName' => 'BSBI',
            'url'           => 'https://bsbi.org',
            'logo'          => 'https://docs.bsbi.org/assets/images/BSBI-long-colour.svg',
            'sameAs'        => ['https://www.instagram.com/bsbibotany/'],
            'identifier'    => [[
                '@type'      => 'PropertyValue',
                'propertyID' => 'Registered charity number (England and Wales)',
                'value'      => '1152954',
            ]],
        ], $jsonLd);
    }

    public function testOptionalPropertiesAreLeftOutAndTheIdDefaultsFromTheUrl(): void
    {
        $publisher = PublisherIdentity::fromConfig(['name' => 'Example Society', 'url' => 'https://example.org/']);

        self::assertSame([
            '@type' => 'Organization',
            '@id'   => 'https://example.org/#organization',
            'name'  => 'Example Society',
            'url'   => 'https://example.org/',
        ], $publisher?->toJsonLd());
        self::assertSame(['@id' => 'https://example.org/#organization'], $publisher->reference());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidConfigProvider(): array
    {
        return [
            'no name'           => [['url' => 'https://example.org']],
            'no url'            => [['name' => 'Example Society']],
            'relative url'      => [['name' => 'Example Society', 'url' => '/about']],
            'sameAs not a list' => [['name' => 'E', 'url' => 'https://example.org', 'sameAs' => 'https://x.org']],
            'bad sameAs url'    => [['name' => 'E', 'url' => 'https://example.org', 'sameAs' => ['instagram']]],
            'bad identifier'    => [['name' => 'E', 'url' => 'https://example.org', 'identifiers' => ['1152954']]],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidConfigProvider')]
    public function testInvalidConfigIsRejected(array $config): void
    {
        $this->expectException(InvalidArgumentException::class);
        PublisherIdentity::fromConfig($config);
    }
}
