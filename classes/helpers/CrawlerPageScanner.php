<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use DateTimeImmutable;
use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Content\Field;

/**
 * Reads Kirby pages into CrawlerPageNodes for RobotsTxtBuilder: each page's
 * URL paths, its "AI answering a question" and "AI training" fields (from the
 * tabs/ai-access blueprint), and whether it needs a role or password to read.
 *
 * A page is restricted on the same terms the access check uses: a role
 * restriction still in force (RoleRestriction, including ancestors), its own
 * `password` field, or a template-wide password from 'templatePasswords'.
 *
 * Paths come from the page URLs in the current language only.
 */
final readonly class CrawlerPageScanner
{
    /**
     * @param mixed $templatePasswords the 'templatePasswords' option value (template => password)
     */
    public function __construct(private mixed $templatePasswords = [])
    {
    }

    /**
     * Read every page in the collection.
     *
     * @param Pages $pages the pages to read, parents before children (e.g. site()->index())
     * @param DateTimeImmutable|null $today the day to judge role restrictions by; defaults to today
     * @return list<CrawlerPageNode>
     */
    public function scan(Pages $pages, ?DateTimeImmutable $today = null): array
    {
        $nodes = [];
        /** @var Page $page */
        foreach ($pages as $page) {
            $parent = $page->parent();
            $nodes[] = new CrawlerPageNode(
                $this->pagePath($page),
                $this->urlPath($page->mediaUrl()) . '/',
                $parent instanceof Page ? $this->pagePath($parent) : null,
                AccessDecision::fromPageField($this->fieldText($page, 'aiAnswering')),
                AccessDecision::fromPageField($this->fieldText($page, 'aiTraining')),
                $this->isRestricted($page, $today),
            );
        }
        return $nodes;
    }

    /**
     * @param Page $page
     * @param DateTimeImmutable|null $today
     * @return bool
     */
    private function isRestricted(Page $page, ?DateTimeImmutable $today): bool
    {
        return RoleRestriction::forPage($page, $today) !== []
            || $this->fieldText($page, 'password') !== ''
            || TemplatePasswordPolicy::passwordForTemplate(
                $page->intendedTemplate()->name(),
                $this->templatePasswords
            ) !== '';
    }

    /**
     * The page's URL path; a home page's ends in '/' so its rule covers only itself.
     *
     * @param Page $page
     * @return string
     */
    private function pagePath(Page $page): string
    {
        $path = $this->urlPath($page->url());
        return $page->isHomePage() ? $path . '/' : $path;
    }

    /**
     * The path part of a URL, without a trailing slash ('' for the site root).
     *
     * @param string $url
     * @return string
     */
    private function urlPath(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        return is_string($path) ? rtrim($path, '/') : '';
    }

    /**
     * @param Page $page
     * @param string $field
     * @return string the field's value as text ('' if missing or not scalar)
     */
    private function fieldText(Page $page, string $field): string
    {
        $value = $page->content()->get($field);
        if (!$value instanceof Field) {
            return '';
        }
        $raw = $value->value();
        return is_scalar($raw) ? trim((string)$raw) : '';
    }
}
