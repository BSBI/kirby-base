<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\RobotsTxtMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Tests for RobotsTxtMatcher: whether robots.txt allows a crawler to fetch a
 * path, following RFC 9309.
 */
final class RobotsTxtMatcherTest extends TestCase
{
    private const string ROBOTS = <<<'TXT'
        # Everyone
        User-agent: *
        Content-Signal: search=yes, ai-input=yes
        Disallow: /panel/
        Disallow: /members/
        Allow: /members/join

        # AI training (closed)
        User-agent: GPTBot
        User-agent: ClaudeBot
        Disallow: /

        User-agent: PerplexityBot
        Disallow: /*.pdf$
        Disallow: /drafts/*/notes

        Sitemap: https://example.org/sitemap.xml
        TXT;

    private function matcher(): RobotsTxtMatcher
    {
        return RobotsTxtMatcher::fromText(self::ROBOTS);
    }

    public function testABotWithoutItsOwnGroupFollowsTheStarGroup(): void
    {
        self::assertTrue($this->matcher()->isAllowed('ChatGPT-User', '/plants/'));
        self::assertFalse($this->matcher()->isAllowed('ChatGPT-User', '/panel/pages'));
    }

    public function testABotNamedInAGroupFollowsOnlyThatGroup(): void
    {
        self::assertFalse($this->matcher()->isAllowed('GPTBot', '/plants/'));
        self::assertFalse($this->matcher()->isAllowed('claudebot', '/'));
        // PerplexityBot's own group doesn't close /panel/, and the '*' group no longer applies
        self::assertTrue($this->matcher()->isAllowed('PerplexityBot', '/panel/'));
    }

    public function testTheLongestMatchingRuleWins(): void
    {
        self::assertFalse($this->matcher()->isAllowed('Googlebot', '/members/area'));
        self::assertTrue($this->matcher()->isAllowed('Googlebot', '/members/join'));
    }

    public function testWildcardsAndEndAnchors(): void
    {
        self::assertFalse($this->matcher()->isAllowed('PerplexityBot', '/files/guide.pdf'));
        self::assertTrue($this->matcher()->isAllowed('PerplexityBot', '/files/guide.pdf?download=1'));
        self::assertFalse($this->matcher()->isAllowed('PerplexityBot', '/drafts/2026/notes/a'));
    }

    public function testRobotsTxtItselfIsAlwaysAllowed(): void
    {
        self::assertTrue($this->matcher()->isAllowed('GPTBot', '/robots.txt'));
    }

    public function testAnEmptyFileAllowsEverything(): void
    {
        self::assertTrue(RobotsTxtMatcher::fromText('')->isAllowed('GPTBot', '/anything'));
    }
}
