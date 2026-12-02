<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\PublisherIdentity;
use BSBI\WebBase\helpers\StructuredDataBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Tests for StructuredDataBuilder: the per-page schema.org graph that tells
 * search engines and AI tools what a page is and who published it.
 */
final class StructuredDataBuilderTest extends TestCase
{
    private const string SITE = 'https://docs.example.org';
    private const string PAGE = 'https://docs.example.org/ddb/importing';

    private function publisher(): PublisherIdentity
    {
        $publisher = PublisherIdentity::fromConfig(['name' => 'Example Society', 'url' => 'https://example.org']);
        self::assertNotNull($publisher);
        return $publisher;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function builder(array $config = [], bool $withPublisher = true): StructuredDataBuilder
    {
        return StructuredDataBuilder::fromConfig(
            $config,
            $withPublisher ? $this->publisher() : null,
            self::SITE,
            'Example Docs'
        );
    }

    /**
     * Builds the graph for a typical content page.
     *
     * @param list<array{name: string, url: string}> $breadcrumb
     * @return array<string, mixed>
     */
    private function graph(
        StructuredDataBuilder $builder,
        string $template = 'content',
        array $breadcrumb = [],
        bool $isHomePage = false,
        string $description = 'How to import records.',
        ?string $dateModified = '2026-11-30',
    ): array {
        return $builder->pageGraph(
            self::PAGE,
            'Importing data',
            $description,
            $template,
            $dateModified,
            'en',
            $breadcrumb,
            $isHomePage
        );
    }

    /**
     * Finds the graph node of a given type.
     *
     * @param array<string, mixed> $graph
     * @return array<string, mixed>|null
     */
    private function node(array $graph, string $type): ?array
    {
        self::assertIsArray($graph['@graph']);
        foreach ($graph['@graph'] as $node) {
            if (is_array($node) && ($node['@type'] ?? null) === $type) {
                return $node;
            }
        }
        return null;
    }

    public function testPageNodeDescribesThePageAndPointsAtTheSiteAndPublisher(): void
    {
        $graph = $this->graph($this->builder());

        self::assertSame('https://schema.org', $graph['@context']);
        self::assertSame([
            '@type'        => 'WebPage',
            '@id'          => self::PAGE . '#webpage',
            'url'          => self::PAGE,
            'name'         => 'Importing data',
            'description'  => 'How to import records.',
            'inLanguage'   => 'en',
            'dateModified' => '2026-11-30',
            'isPartOf'     => ['@id' => self::SITE . '/#website'],
            'publisher'    => ['@id' => 'https://example.org/#organization'],
            'breadcrumb'   => ['@id' => self::PAGE . '#breadcrumb'],
        ], $this->node($graph, 'WebPage'));
        self::assertNotNull($this->node($graph, 'Organization'));
    }

    public function testTemplateChoosesTheTypeAndArticlesNameThePublisherAsAuthor(): void
    {
        $graph = $this->graph($this->builder(['types' => ['content' => 'TechArticle']]));

        $page = $this->node($graph, 'TechArticle');
        self::assertNotNull($page);
        self::assertSame('Importing data', $page['headline']);
        self::assertSame(['@id' => 'https://example.org/#organization'], $page['author']);
        self::assertNull($this->node($graph, 'WebPage'));
    }

    public function testOtherTemplatesUseTheDefaultType(): void
    {
        $graph = $this->graph(
            $this->builder(['types' => ['content' => 'TechArticle'], 'default' => 'CollectionPage']),
            'category'
        );

        self::assertNotNull($this->node($graph, 'CollectionPage'));
    }

    public function testWithoutAPublisherThereIsNoOrganizationOrPublisherReference(): void
    {
        $graph = $this->graph($this->builder(['types' => ['content' => 'TechArticle']], false));

        $page = $this->node($graph, 'TechArticle');
        self::assertNotNull($page);
        self::assertArrayNotHasKey('publisher', $page);
        self::assertArrayNotHasKey('author', $page);
        self::assertNull($this->node($graph, 'Organization'));
    }

    public function testEmptyValuesAreLeftOut(): void
    {
        $page = $this->node($this->graph($this->builder(), description: '', dateModified: null), 'WebPage');

        self::assertNotNull($page);
        self::assertArrayNotHasKey('description', $page);
        self::assertArrayNotHasKey('dateModified', $page);
    }

    public function testBreadcrumbRunsFromHomeThroughAncestorsToThePage(): void
    {
        $graph = $this->graph($this->builder(), breadcrumb: [
            ['name' => 'DDb', 'url' => self::SITE . '/ddb'],
        ]);

        self::assertSame(['@id' => self::PAGE . '#breadcrumb'], $this->node($graph, 'WebPage')['breadcrumb'] ?? null);
        self::assertSame([
            '@type'           => 'BreadcrumbList',
            '@id'             => self::PAGE . '#breadcrumb',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Example Docs', 'item' => self::SITE . '/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'DDb', 'item' => self::SITE . '/ddb'],
                ['@type' => 'ListItem', 'position' => 3, 'name' => 'Importing data', 'item' => self::PAGE],
            ],
        ], $this->node($graph, 'BreadcrumbList'));
    }

    public function testHomePageHasNoBreadcrumb(): void
    {
        $graph = $this->graph($this->builder(), isHomePage: true);

        self::assertNull($this->node($graph, 'BreadcrumbList'));
        self::assertArrayNotHasKey('breadcrumb', $this->node($graph, 'WebPage') ?? []);
    }

    public function testInvalidTypeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->builder(['types' => ['content' => 'tech article']]);
    }
}
