<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\CloudflareApiException;
use BSBI\WebBase\helpers\CloudflareClient;
use BSBI\WebBase\helpers\CloudflareSettings;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CloudflareSettings and CloudflareClient: reading the 'cloudflare'
 * option and calling the GraphQL Analytics API.
 */
final class CloudflareClientTest extends TestCase
{
    public function testSettingsNeedAZoneAndATokenForApiAccess(): void
    {
        self::assertTrue(CloudflareSettings::fromConfig(['zoneId' => 'z1', 'apiToken' => 't'])->hasApiAccess());
        self::assertFalse(CloudflareSettings::fromConfig(['zoneId' => 'z1'])->hasApiAccess());
        self::assertFalse(CloudflareSettings::fromConfig(null)->hasApiAccess());
    }

    public function testTheHostnameDefaultsToTheSitesOwn(): void
    {
        self::assertSame('docs.example.org', CloudflareSettings::fromConfig([], 'docs.example.org')->hostname());
        self::assertSame(
            'www.example.org',
            CloudflareSettings::fromConfig(['hostname' => ' www.example.org '], 'docs.example.org')->hostname()
        );
    }

    public function testSettingsRejectAValueThatIsNotText(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CloudflareSettings::fromConfig(['zoneId' => 42]);
    }

    public function testPostsTheQueryWithTheTokenAndReturnsTheData(): void
    {
        $sent = [];
        $client = new CloudflareClient(
            CloudflareSettings::fromConfig(['zoneId' => 'z1', 'apiToken' => 'secret']),
            static function (string $url, string $token, string $body) use (&$sent): array {
                $sent = [$url, $token, json_decode($body, true)];
                return [200, ['data' => ['viewer' => ['zones' => []]], 'errors' => null]];
            }
        );

        $data = $client->query('{ viewer { zones { x } } }');

        self::assertSame(['viewer' => ['zones' => []]], $data);
        self::assertSame('https://api.cloudflare.com/client/v4/graphql', $sent[0]);
        self::assertSame('secret', $sent[1]);
        self::assertSame(['query' => '{ viewer { zones { x } } }'], $sent[2]);
    }

    public function testGraphqlErrorsBecomeAnExceptionWithoutTheToken(): void
    {
        $client = new CloudflareClient(
            CloudflareSettings::fromConfig(['zoneId' => 'z1', 'apiToken' => 'secret']),
            static fn (string $url, string $token, string $body): array
                => [200, ['data' => null, 'errors' => [['message' => 'does not have access to the path']]]]
        );

        try {
            $client->query('{ x }');
            self::fail('Expected an exception');
        } catch (CloudflareApiException $e) {
            self::assertStringContainsString('does not have access to the path', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function testAnHttpErrorBecomesAnException(): void
    {
        $client = new CloudflareClient(
            CloudflareSettings::fromConfig(['zoneId' => 'z1', 'apiToken' => 'secret']),
            static fn (string $url, string $token, string $body): array => [403, ['success' => false]]
        );

        $this->expectException(CloudflareApiException::class);
        $this->expectExceptionMessage('HTTP 403');
        $client->query('{ x }');
    }

    public function testAnHttpErrorIncludesCloudflaresExplanation(): void
    {
        $client = new CloudflareClient(
            CloudflareSettings::fromConfig(['zoneId' => 'z1', 'apiToken' => 'secret']),
            static fn (string $url, string $token, string $body): array
                => [400, ['errors' => [['message' => 'Invalid request headers']]]]
        );

        $this->expectExceptionMessage("Cloudflare's API answered HTTP 400: Invalid request headers");
        $client->query('{ x }');
    }

    public function testWithoutApiAccessNothingIsSent(): void
    {
        $called = false;
        $client = new CloudflareClient(
            CloudflareSettings::fromConfig(['zoneId' => 'z1']),
            static function () use (&$called): array {
                $called = true;
                return [200, []];
            }
        );

        try {
            $client->query('{ x }');
            self::fail('Expected an exception');
        } catch (CloudflareApiException) {
            self::assertFalse($called);
        }
    }
}
