<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\AccessDecision;
use BSBI\WebBase\helpers\CrawlerPageNode;
use BSBI\WebBase\helpers\CrawlerPolicy;
use BSBI\WebBase\helpers\RobotsTxtBuilder;
use BSBI\WebBase\helpers\RobotsTxtMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for RobotsTxtBuilder: turning a CrawlerPolicy plus per-page decisions
 * into robots.txt groups.
 *
 * robots.txt bots obey only the most specific group naming them, and within a
 * group the longest matching path wins — so these tests check both what each
 * group contains and that pages inherit by path the way the Panel shows.
 */
final class RobotsTxtBuilderTest extends TestCase
{
    private const string SITEMAP = 'https://example.org/sitemap.xml';

    /**
     * Builds robots.txt for a config and set of page nodes.
     *
     * @param array<string, mixed> $config
     * @param list<CrawlerPageNode> $nodes
     */
    private function build(array $config, array $nodes = [], string $additional = '', bool $siteRestricted = false): string
    {
        return (new RobotsTxtBuilder(CrawlerPolicy::fromConfig($config)))
            ->build($nodes, self::SITEMAP, $additional, $siteRestricted);
    }

    /**
     * Returns the lines of the group whose User-agent list contains the bot.
     *
     * @return list<string>
     */
    private function groupFor(string $robots, string $bot): array
    {
        foreach (preg_split('/\n{2,}/', trim($robots)) ?: [] as $block) {
            $lines = array_values(array_filter(
                explode("\n", $block),
                static fn (string $l): bool => $l !== '' && !str_starts_with($l, '#')
            ));
            if (in_array('User-agent: ' . $bot, $lines, true)) {
                return array_values(array_filter(
                    $lines,
                    static fn (string $l): bool => !str_starts_with($l, 'User-agent:')
                ));
            }
        }
        return [];
    }

    private function node(
        string $path,
        ?string $parent = null,
        ?AccessDecision $answering = null,
        ?AccessDecision $training = null,
        bool $restricted = false
    ): CrawlerPageNode {
        $media = '/media/pages' . ($path === '/' ? '/home' : $path) . '/';
        return new CrawlerPageNode($path, $media, $parent, $answering, $training, $restricted);
    }

    public function testDefaultOutputKeepsTheHistoricBlocks(): void
    {
        $robots = $this->build([]);

        self::assertContains('Disallow: /media/', $this->groupFor($robots, '*'));
        self::assertSame(['Disallow: /'], $this->groupFor($robots, 'GPTBot'));
        self::assertSame(['Disallow: /'], $this->groupFor($robots, 'PerplexityBot'));
        self::assertStringContainsString('Sitemap: ' . self::SITEMAP, $robots);
    }

    public function testSearchEnginesFallBackToTheWildcardGroup(): void
    {
        $robots = $this->build([]);

        // Applebot is a search engine; only Applebot-Extended is Apple's AI-training token.
        self::assertSame([], $this->groupFor($robots, 'Applebot'));
        self::assertSame(['Disallow: /'], $this->groupFor($robots, 'Applebot-Extended'));
    }

    public function testOpenAudienceWithNoPageRulesGetsNoGroupOfItsOwn(): void
    {
        $robots = $this->build(['audiences' => ['ai-answering' => 'open']]);

        self::assertSame([], $this->groupFor($robots, 'ChatGPT-User'));
        self::assertSame(['Disallow: /'], $this->groupFor($robots, 'GPTBot'));
    }

    public function testBotsOfTheSameAudienceShareOneGroup(): void
    {
        $robots = $this->build([]);

        self::assertSame(1, substr_count($robots, 'User-agent: ClaudeBot'));
        $gptBlock = array_values(array_filter(
            preg_split('/\n{2,}/', $robots) ?: [],
            static fn (string $block): bool => str_contains($block, "User-agent: GPTBot\n")
        ));
        self::assertCount(1, $gptBlock);
        self::assertStringContainsString("User-agent: ClaudeBot\n", $gptBlock[0]);
    }

    public function testPageClosedToTrainingIsDisallowedWithItsFilesWhenTrainingIsOpen(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-training' => 'open']],
            [$this->node('/keys', training: AccessDecision::Closed)]
        );

        $group = $this->groupFor($robots, 'GPTBot');
        self::assertContains('Disallow: /keys$', $group);
        self::assertContains('Disallow: /keys/', $group);
        self::assertContains('Disallow: /media/pages/keys/', $group);
        // A specific group replaces '*', so the technical blocks are repeated.
        self::assertContains('Disallow: /panel/', $group);
    }

    public function testPageOpenToAnsweringIsAllowedWhenAnsweringIsClosedSiteWide(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-answering' => 'closed'], 'disallowPaths' => ['/panel/']],
            [$this->node('/guides', answering: AccessDecision::Open)]
        );

        $group = $this->groupFor($robots, 'ChatGPT-User');
        self::assertContains('Disallow: /', $group);
        self::assertContains('Allow: /guides$', $group);
        self::assertContains('Allow: /guides/', $group);
        self::assertContains('Allow: /media/pages/guides/', $group);
    }

    public function testAllowIsNotEmittedUnderATechnicalDisallow(): void
    {
        // '/media/' is disallowed for everyone by default, so opening a page to AI
        // must not open its files to AI while search engines are still kept out.
        $robots = $this->build([], [$this->node('/guides', answering: AccessDecision::Open)]);

        $group = $this->groupFor($robots, 'ChatGPT-User');
        self::assertContains('Allow: /guides/', $group);
        self::assertNotContains('Allow: /media/pages/guides/', $group);
    }

    public function testChildInheritsItsParentsDecisionWithoutARuleOfItsOwn(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-training' => 'open']],
            [
                $this->node('/keys', training: AccessDecision::Closed),
                $this->node('/keys/family', '/keys'),
            ]
        );

        self::assertStringNotContainsString('/keys/family', $robots);
    }

    public function testChildCanReopenUnderAClosedParent(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-training' => 'open']],
            [
                $this->node('/keys', training: AccessDecision::Closed),
                $this->node('/keys/family', '/keys', training: AccessDecision::Open),
            ]
        );

        self::assertContains('Allow: /keys/family/', $this->groupFor($robots, 'GPTBot'));
    }

    public function testUndecidedPageFollowsTheFallback(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-training' => 'open'], 'undecided' => 'closed'],
            [$this->node('/tetrads', training: AccessDecision::Undecided)]
        );

        self::assertContains('Disallow: /tetrads/', $this->groupFor($robots, 'GPTBot'));
    }

    public function testRestrictedPagesAreClosedToEveryCrawlerAndCannotBeReopened(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-answering' => 'open']],
            [
                $this->node('/members', restricted: true),
                $this->node('/members/news', '/members', answering: AccessDecision::Open),
            ]
        );

        $wildcard = $this->groupFor($robots, '*');
        self::assertContains('Disallow: /members/', $wildcard);
        self::assertContains('Disallow: /media/pages/members/', $wildcard);
        self::assertStringNotContainsString('Allow: /members/news', $robots);
    }

    public function testRestrictedPagesCanBeLeftOutSoTheirAddressesStayPrivate(): void
    {
        // The login protects them; listing them only publishes their addresses
        // (bsbi-web #1019). Their descendants still get no Allow line.
        $robots = $this->build(
            ['audiences' => ['ai-answering' => 'open'], 'listRestrictedPages' => false],
            [
                $this->node('/committee-meeting', restricted: true),
                $this->node('/committee-meeting/minutes', '/committee-meeting', answering: AccessDecision::Open),
                $this->node('/plants'),
            ]
        );

        self::assertStringNotContainsString('committee-meeting', $robots);
        self::assertContains('Disallow: /media/', $this->groupFor($robots, '*'));
    }

    public function testRestrictedPathsAreRepeatedInEverySpecificGroup(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-training' => 'open']],
            [
                $this->node('/members', restricted: true),
                $this->node('/keys', training: AccessDecision::Closed),
            ]
        );

        self::assertContains('Disallow: /members/', $this->groupFor($robots, 'GPTBot'));
    }

    public function testHomePageRuleCoversOnlyTheHomePage(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-training' => 'open']],
            [$this->node('/', training: AccessDecision::Closed)]
        );

        $group = $this->groupFor($robots, 'GPTBot');
        self::assertContains('Disallow: /$', $group);
        self::assertNotContains('Disallow: /', $group);
    }

    public function testBotAccessOverrideGivesThatBotItsOwnRules(): void
    {
        $robots = $this->build([
            'audiences' => ['ai-answering' => 'open'],
            'botAccess' => ['PerplexityBot' => 'closed', 'GPTBot' => 'open'],
        ]);

        self::assertSame(['Disallow: /'], $this->groupFor($robots, 'PerplexityBot'));
        self::assertSame([], $this->groupFor($robots, 'OAI-SearchBot'));
        self::assertSame([], $this->groupFor($robots, 'GPTBot'));
    }

    public function testEveryoneClosedBlocksTheWholeSite(): void
    {
        $robots = $this->build(['audiences' => ['everyone' => 'closed']]);

        self::assertSame(['Disallow: /'], $this->groupFor($robots, '*'));
    }

    public function testRestrictedSiteBlocksEveryCrawler(): void
    {
        $robots = $this->build(['audiences' => ['ai-answering' => 'open']], [], '', true);

        self::assertSame(['Disallow: /'], $this->groupFor($robots, '*'));
        self::assertStringNotContainsString('Content-Signal', $robots);
    }

    public function testAdditionalRulesAndContentSignalGoInTheWildcardGroup(): void
    {
        $robots = $this->build(
            ['audiences' => ['ai-answering' => 'open', 'ai-training' => 'closed']],
            [],
            "Disallow: /legacy/\n"
        );

        $wildcard = $this->groupFor($robots, '*');
        self::assertContains('Disallow: /legacy/', $wildcard);
        self::assertContains('Content-Signal: search=yes, ai-input=yes, ai-train=no', $wildcard);
    }

    public function testGroupCommentShowsAnUndecidedAudienceAsToDecide(): void
    {
        $robots = $this->build(['audiences' => ['ai-training' => 'undecided']]);

        self::assertStringContainsString("# AI training (to decide, treated as not allowed)\nUser-agent: GPTBot", $robots);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function searchAndLoginPaths(): array
    {
        return [
            'the search page'           => ['/search', false],
            'a search with a query'     => ['/search?q=orchids', false],
            'below the search page'     => ['/search/page:2', false],
            'the login page'            => ['/login', false],
            'the login page with a query' => ['/login?redirect=/members', false],
            'below the login page'      => ['/login/reset', false],
            'a page that starts search' => ['/searching-for-hybrids', true],
            'a page that starts login'  => ['/login-help', true],
            'the home page'             => ['/', true],
        ];
    }

    #[DataProvider('searchAndLoginPaths')]
    public function testTheDefaultsCloseSearchAndLoginWithOrWithoutASlashOrQuery(string $path, bool $allowed): void
    {
        // 'Disallow: /search/' alone left /search and /search?q=… open, and they
        // were among the most-crawled addresses (bsbi-web #1019)
        $matcher = RobotsTxtMatcher::fromText($this->build([]));

        self::assertSame($allowed, $matcher->isAllowed('Googlebot', $path));
    }
}
