<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\FathomApiException;
use BSBI\WebBase\helpers\FathomClient;
use BSBI\WebBase\helpers\FathomSettings;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Tests for FathomSettings (the 'fathom' config option) and FathomClient (the
 * Fathom Analytics API), with the HTTP call replaced by a closure.
 */
final class FathomClientTest extends TestCase
{
    public function testSettingsReadTheTokenAndSiteId(): void
    {
        $settings = FathomSettings::fromConfig(['apiToken' => ' secret ', 'siteId' => 'ABCDEF']);

        self::assertSame('ABCDEF', $settings->siteId());
        self::assertTrue($settings->hasApiAccess());
    }

    public function testMissingConfigMeansNoApiAccess(): void
    {
        self::assertFalse(FathomSettings::fromConfig([])->hasApiAccess());
        self::assertFalse(FathomSettings::fromConfig(null)->hasApiAccess());
        self::assertFalse(FathomSettings::fromConfig(['siteId' => 'ABCDEF'])->hasApiAccess());
        self::assertSame('ABCDEF', FathomSettings::fromConfig(['siteId' => 'ABCDEF'])->siteId());
    }

    public function testSettingsRejectNonTextValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FathomSettings::fromConfig(['apiToken' => 123]);
    }

    public function testAggregateCallsTheAggregationsEndpointForTheSite(): void
    {
        $calls = [];
        $client = new FathomClient(
            FathomSettings::fromConfig(['apiToken' => 'secret', 'siteId' => 'ABCDEF']),
            static function (string $url, string $token) use (&$calls): array {
                $calls[] = [$url, $token];
                return [200, [['visits' => '12', 'referrer_hostname' => 'https://chatgpt.com']]];
            }
        );

        $rows = $client->aggregate([
            'aggregates'     => 'visits',
            'field_grouping' => 'referrer_hostname',
            'filters'        => [['property' => 'utm_source', 'operator' => 'is', 'value' => 'chatgpt.com']],
        ]);

        self::assertSame([['visits' => '12', 'referrer_hostname' => 'https://chatgpt.com']], $rows);
        self::assertCount(1, $calls);
        [$url, $token] = $calls[0];
        self::assertSame('secret', $token);
        self::assertStringStartsWith('https://api.usefathom.com/v1/aggregations?', $url);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('pageview', $query['entity']);
        self::assertSame('ABCDEF', $query['entity_id']);
        self::assertSame('referrer_hostname', $query['field_grouping']);
        self::assertSame(
            '[{"property":"utm_source","operator":"is","value":"chatgpt.com"}]',
            $query['filters']
        );
    }

    public function testAnErrorResponseThrowsWithoutRevealingTheToken(): void
    {
        $client = new FathomClient(
            FathomSettings::fromConfig(['apiToken' => 'secret', 'siteId' => 'ABCDEF']),
            static fn (string $url, string $token): array => [401, ['error' => 'Unauthenticated']]
        );

        try {
            $client->aggregate(['aggregates' => 'visits']);
            self::fail('Expected a FathomApiException');
        } catch (FathomApiException $e) {
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('Unauthenticated', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function testAnUnexpectedBodyThrows(): void
    {
        $client = new FathomClient(
            FathomSettings::fromConfig(['apiToken' => 'secret', 'siteId' => 'ABCDEF']),
            static fn (string $url, string $token): array => [200, 'not json']
        );

        $this->expectException(FathomApiException::class);
        $client->aggregate(['aggregates' => 'visits']);
    }

    public function testWithoutApiAccessTheClientRefusesToCall(): void
    {
        $client = new FathomClient(
            FathomSettings::fromConfig(['siteId' => 'ABCDEF']),
            static fn (string $url, string $token): array => [200, []]
        );

        $this->expectException(FathomApiException::class);
        $client->aggregate(['aggregates' => 'visits']);
    }
}
