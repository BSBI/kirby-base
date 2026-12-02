<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use InvalidArgumentException;

/**
 * Builds the schema.org graph for one page: what the page is, which site it
 * belongs to, who published it, and where it sits in the site.
 *
 * Search engines and AI tools use this to credit and link to the original
 * page. The publisher comes from PublisherIdentity; the page type comes from
 * the 'structuredData' config option, by template:
 *
 *     'structuredData' => [
 *         'types'   => ['content' => 'TechArticle'],  // template => schema.org type
 *         'default' => 'WebPage',                     // every other template
 *     ],
 *
 * Article types also name the publisher as author, as Google expects an
 * author on articles. See documentation/attribution.md.
 */
final readonly class StructuredDataBuilder
{
    /** Types that are articles, which carry a headline and an author. */
    private const array ARTICLE_TYPES = ['Article', 'TechArticle', 'NewsArticle', 'BlogPosting', 'ScholarlyArticle'];

    /**
     * @param PublisherIdentity|null $publisher the site's publisher, if configured
     * @param string $siteUrl the site's URL, without a trailing slash
     * @param string $siteName the public site name
     * @param array<string, string> $types schema.org type by template name
     * @param string $defaultType the type for templates not in $types
     */
    private function __construct(
        private ?PublisherIdentity $publisher,
        private string $siteUrl,
        private string $siteName,
        private array $types,
        private string $defaultType,
    ) {
    }

    /**
     * Build from the 'structuredData' config option.
     *
     * @param array<mixed> $config the option value
     * @param PublisherIdentity|null $publisher the site's publisher, if configured
     * @param string $siteUrl the site's URL
     * @param string $siteName the public site name
     * @return self
     * @throws InvalidArgumentException if a configured type is not a schema.org type name
     */
    public static function fromConfig(
        array $config,
        ?PublisherIdentity $publisher,
        string $siteUrl,
        string $siteName
    ): self {
        $types = $config['types'] ?? [];
        if (!is_array($types)) {
            throw new InvalidArgumentException('structuredData.types must map template names to schema.org types');
        }
        $checkedTypes = [];
        foreach ($types as $template => $type) {
            $checkedTypes[(string)$template] = self::schemaType($type, "structuredData.types.{$template}");
        }

        return new self(
            $publisher,
            rtrim($siteUrl, '/'),
            $siteName,
            $checkedTypes,
            self::schemaType($config['default'] ?? 'WebPage', 'structuredData.default'),
        );
    }

    /**
     * The JSON-LD graph for a page.
     *
     * @param string $url the page's canonical URL
     * @param string $title the page title
     * @param string $description the page description ('' for none)
     * @param string $template the page's template name, which chooses its type
     * @param string|null $dateModified when the content was last revised (ISO 8601), if known
     * @param string $language the content language code ('' if unknown)
     * @param list<array{name: string, url: string}> $breadcrumb ancestors, top first, excluding home
     * @param bool $isHomePage whether this is the home page (which has no breadcrumb)
     * @return array<string, mixed>
     */
    public function pageGraph(
        string $url,
        string $title,
        string $description,
        string $template,
        ?string $dateModified,
        string $language,
        array $breadcrumb,
        bool $isHomePage
    ): array {
        $type = $this->types[$template] ?? $this->defaultType;
        $isArticle = in_array($type, self::ARTICLE_TYPES, true);

        $page = ['@type' => $type, '@id' => $url . '#webpage', 'url' => $url, 'name' => $title];
        if ($isArticle) {
            $page['headline'] = $title;
        }
        if ($description !== '') {
            $page['description'] = $description;
        }
        if ($language !== '') {
            $page['inLanguage'] = $language;
        }
        if ($dateModified !== null && $dateModified !== '') {
            $page['dateModified'] = $dateModified;
        }
        $page['isPartOf'] = ['@id' => $this->siteUrl . '/#website'];
        if ($this->publisher !== null) {
            $page['publisher'] = $this->publisher->reference();
            if ($isArticle) {
                $page['author'] = $this->publisher->reference();
            }
        }

        $graph = [];
        if ($this->publisher !== null) {
            $graph[] = $this->publisher->toJsonLd();
        }
        if (!$isHomePage) {
            $page['breadcrumb'] = ['@id' => $url . '#breadcrumb'];
            $graph[] = $page;
            $graph[] = $this->breadcrumbList($url, $title, $breadcrumb);
        } else {
            $graph[] = $page;
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /**
     * The breadcrumb from the home page, through the ancestors, to the page.
     *
     * @param string $url
     * @param string $title
     * @param list<array{name: string, url: string}> $ancestors
     * @return array<string, mixed>
     */
    private function breadcrumbList(string $url, string $title, array $ancestors): array
    {
        $trail = [
            ['name' => $this->siteName, 'url' => $this->siteUrl . '/'],
            ...$ancestors,
            ['name' => $title, 'url' => $url],
        ];
        $items = [];
        foreach ($trail as $index => $crumb) {
            $items[] = [
                '@type'    => 'ListItem',
                'position' => $index + 1,
                'name'     => $crumb['name'],
                'item'     => $crumb['url'],
            ];
        }
        return ['@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb', 'itemListElement' => $items];
    }

    /**
     * @param mixed $type
     * @param string $context
     * @return string
     * @throws InvalidArgumentException if the value is not a schema.org type name
     */
    private static function schemaType(mixed $type, string $context): string
    {
        if (!is_string($type) || preg_match('/^[A-Z][A-Za-z]+$/', $type) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '%s: %s is not a schema.org type name (e.g. WebPage, TechArticle)',
                $context,
                var_export($type, true)
            ));
        }
        return $type;
    }
}
