<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\AccessDecision;
use BSBI\WebBase\helpers\CrawlerAudience;
use BSBI\WebBase\helpers\CrawlerPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CrawlerPolicy: reading a site's 'crawlers' config into decisions
 * per audience, and rejecting config that would silently do the wrong thing.
 */
final class CrawlerPolicyTest extends TestCase
{
    public function testDefaultsKeepSearchOpenAndEveryAutomatedAudienceClosed(): void
    {
        $policy = CrawlerPolicy::fromConfig([]);

        self::assertTrue($policy->isOpenFor(CrawlerAudience::Everyone));
        self::assertFalse($policy->isOpenFor(CrawlerAudience::AiAnswering));
        self::assertFalse($policy->isOpenFor(CrawlerAudience::AiTraining));
        self::assertFalse($policy->isOpenFor(CrawlerAudience::SeoTools));
        self::assertFalse($policy->isOpenFor(CrawlerAudience::Scrapers));
    }

    public function testUndecidedFollowsTheConfiguredFallback(): void
    {
        $closed = CrawlerPolicy::fromConfig(['audiences' => ['ai-training' => 'undecided']]);
        $open = CrawlerPolicy::fromConfig([
            'audiences' => ['ai-training' => 'undecided'],
            'undecided' => 'open',
        ]);

        self::assertSame(AccessDecision::Undecided, $closed->decisionFor(CrawlerAudience::AiTraining));
        self::assertFalse($closed->isOpenFor(CrawlerAudience::AiTraining));
        self::assertTrue($open->isOpenFor(CrawlerAudience::AiTraining));
    }

    public function testNoAudienceIsMoreOpenThanEveryone(): void
    {
        $policy = CrawlerPolicy::fromConfig([
            'audiences' => ['everyone' => 'closed', 'ai-answering' => 'open'],
        ]);

        self::assertFalse($policy->isOpenFor(CrawlerAudience::AiAnswering));
        self::assertFalse($policy->resolve(AccessDecision::Open, CrawlerAudience::AiAnswering));
    }

    public function testExtraBotsAreAddedAndExistingBotsCanBeReclassified(): void
    {
        $policy = CrawlerPolicy::fromConfig([
            'bots' => ['NewAiBot' => 'ai-training', 'Amazonbot' => 'ai-answering'],
        ]);

        self::assertSame(CrawlerAudience::AiTraining, $policy->bots()['NewAiBot']);
        self::assertSame(CrawlerAudience::AiAnswering, $policy->bots()['Amazonbot']);
        self::assertSame(CrawlerAudience::AiTraining, $policy->bots()['GPTBot']);
    }

    public function testBotAccessOverridesAreRead(): void
    {
        $policy = CrawlerPolicy::fromConfig(['botAccess' => ['PerplexityBot' => 'closed']]);

        self::assertSame(AccessDecision::Closed, $policy->botAccessFor('PerplexityBot'));
        self::assertNull($policy->botAccessFor('GPTBot'));
    }

    public function testDisallowPathsCanBeReplacedAndProtectedPathsAdded(): void
    {
        $policy = CrawlerPolicy::fromConfig([
            'disallowPaths' => ['/panel/'],
            'protectedPaths' => ['/members/'],
        ]);

        self::assertSame(['/panel/', '/members/'], $policy->disallowPaths());
    }

    public function testRestrictedPagesAreListedUnlessTheSiteSaysNot(): void
    {
        self::assertTrue(CrawlerPolicy::fromConfig([])->listsRestrictedPages());
        self::assertTrue(CrawlerPolicy::fromConfig(['listRestrictedPages' => true])->listsRestrictedPages());
        self::assertFalse(CrawlerPolicy::fromConfig(['listRestrictedPages' => false])->listsRestrictedPages());
    }

    public function testListRestrictedPagesMustBeTrueOrFalse(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('crawlers.listRestrictedPages');

        CrawlerPolicy::fromConfig(['listRestrictedPages' => 'no']);
    }

    public function testDefaultDisallowPaths(): void
    {
        self::assertSame(
            [
                '/kirby/', '/panel/', '/site/', '/content/', '/media/',
                '/search$', '/search?', '/search/',
                '/login$', '/login?', '/login/',
            ],
            CrawlerPolicy::fromConfig([])->disallowPaths()
        );
    }

    public function testContentSignalReflectsSiteDecisionsAndOmitsUndecided(): void
    {
        $policy = CrawlerPolicy::fromConfig([
            'audiences' => ['ai-answering' => 'open', 'ai-training' => 'undecided'],
        ]);

        self::assertSame('search=yes, ai-input=yes', $policy->contentSignal());
    }

    public function testContentSignalCanBeSwitchedOff(): void
    {
        self::assertNull(CrawlerPolicy::fromConfig(['contentSignal' => false])->contentSignal());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidConfigProvider(): array
    {
        return [
            'unknown audience'          => [['audiences' => ['ai' => 'open']]],
            'unknown decision'          => [['audiences' => ['ai-training' => 'maybe']]],
            'undecided fallback'        => [['undecided' => 'undecided']],
            'bot with space'            => [['bots' => ['Kangaroo Bot' => 'ai-training']]],
            'bot with unknown audience' => [['bots' => ['NewBot' => 'robots']]],
            'bot access value'          => [['botAccess' => ['GPTBot' => 'yes']]],
            'path without slash'        => [['protectedPaths' => ['members/']]],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @dataProvider invalidConfigProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidConfigProvider')]
    public function testInvalidConfigIsRejected(array $config): void
    {
        $this->expectException(InvalidArgumentException::class);
        CrawlerPolicy::fromConfig($config);
    }
}
