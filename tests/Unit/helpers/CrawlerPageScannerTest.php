<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\AccessDecision;
use BSBI\WebBase\helpers\CrawlerPageNode;
use BSBI\WebBase\helpers\CrawlerPageScanner;
use BSBI\WebBase\Testing\KirbyTestEnvironment;
use DateTimeImmutable;
use Kirby\Cms\Page;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CrawlerPageScanner: reading the AI decision fields and access
 * restrictions off Kirby pages into CrawlerPageNodes.
 */
final class CrawlerPageScannerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        KirbyTestEnvironment::boot('kirby-base-crawler-scanner-tests');
    }

    /**
     * Scans a standalone tree and returns its nodes keyed by path.
     *
     * @param array<int, array<string, mixed>> $children
     * @param array<string, string> $templatePasswords
     * @return array<string, CrawlerPageNode>
     */
    private function scan(array $children, array $templatePasswords = []): array
    {
        $root = new Page(['slug' => 'root', 'content' => ['title' => 'Root'], 'children' => $children]);
        $nodes = (new CrawlerPageScanner($templatePasswords))
            ->scan($root->index(), new DateTimeImmutable('2026-12-02'));

        $byPath = [];
        foreach ($nodes as $node) {
            $byPath[$node->path] = $node;
        }
        return $byPath;
    }

    /**
     * @param array<string, string> $content
     * @param array<int, array<string, mixed>> $children
     * @return array<string, mixed>
     */
    private function page(string $slug, array $content = [], array $children = [], string $template = 'default'): array
    {
        return [
            'slug'     => $slug,
            'template' => $template,
            'content'  => ['title' => $slug, ...$content],
            'children' => $children,
        ];
    }

    public function testReadsPathsAndParentsInTreeOrder(): void
    {
        $nodes = $this->scan([$this->page('guides', [], [$this->page('recording')])]);

        self::assertSame(['/root/guides', '/root/guides/recording'], array_keys($nodes));
        self::assertSame('/root/guides', $nodes['/root/guides/recording']->parentPath);
        self::assertSame('/media/pages/root/guides/recording/', $nodes['/root/guides/recording']->mediaPath);
    }

    public function testReadsAiDecisionsAndTreatsEmptyOrInheritAsFollowingTheParent(): void
    {
        $nodes = $this->scan([
            $this->page('a', ['aiAnswering' => 'open', 'aiTraining' => 'undecided']),
            $this->page('b', ['aiAnswering' => 'inherit', 'aiTraining' => '']),
        ]);

        self::assertSame(AccessDecision::Open, $nodes['/root/a']->aiAnswering);
        self::assertSame(AccessDecision::Undecided, $nodes['/root/a']->aiTraining);
        self::assertNull($nodes['/root/b']->aiAnswering);
        self::assertNull($nodes['/root/b']->aiTraining);
    }

    public function testPagesNeedingARoleOrPasswordAreRestricted(): void
    {
        $nodes = $this->scan([
            $this->page('members', ['requiredRoles' => 'member']),
            $this->page('secret', ['password' => 'letmein']),
            $this->page('order', [], [], 'order'),
            $this->page('open'),
        ], ['order' => 'shared']);

        self::assertTrue($nodes['/root/members']->restricted);
        self::assertTrue($nodes['/root/secret']->restricted);
        self::assertTrue($nodes['/root/order']->restricted);
        self::assertFalse($nodes['/root/open']->restricted);
    }

    public function testALapsedRoleRestrictionNoLongerRestricts(): void
    {
        $nodes = $this->scan([
            $this->page('news', ['requiredRoles' => 'member', 'requiredRolesUntil' => '2026-01-01']),
        ]);

        self::assertFalse($nodes['/root/news']->restricted);
    }
}
