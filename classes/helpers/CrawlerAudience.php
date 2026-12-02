<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

/**
 * Who is reading the site automatically, grouped by what they do with it.
 *
 * The first three cases mirror the audiences used for access decisions in
 * the digital strategy ("Everyone", "AI answering a question", "AI training"),
 * so a decision made there maps straight onto config. The last two are
 * operational groupings with no strategic value to the site; they are closed
 * by default.
 *
 * The case values are the keys used in the 'crawlers' config option.
 */
enum CrawlerAudience: string
{
    /** Search engines: how people find pages. Served by the robots.txt '*' group. */
    case Everyone = 'everyone';

    /** A person asks an AI a question; it looks the page up and links back to it. */
    case AiAnswering = 'ai-answering';

    /** Content collected to train an AI model, with no link back. */
    case AiTraining = 'ai-training';

    /** Commercial SEO, advertising and marketing-intelligence crawlers. */
    case SeoTools = 'seo-tools';

    /** General-purpose scrapers and dataset builders. */
    case Scrapers = 'scrapers';

    /**
     * A human-readable label, as used in the strategy and the Panel.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Everyone    => 'Everyone (search engines)',
            self::AiAnswering => 'AI answering a question',
            self::AiTraining  => 'AI training',
            self::SeoTools    => 'SEO and marketing tools',
            self::Scrapers    => 'Scrapers and dataset builders',
        };
    }

    /**
     * Whether pages can carry their own decision for this audience in the Panel.
     *
     * @return bool
     */
    public function hasPageDecisions(): bool
    {
        return $this === self::AiAnswering || $this === self::AiTraining;
    }

    /**
     * The Kirby page field that holds a page's decision for this audience.
     *
     * @return string|null the field name, or null if pages can't decide for this audience
     */
    public function pageField(): ?string
    {
        return match ($this) {
            self::AiAnswering => 'aiAnswering',
            self::AiTraining  => 'aiTraining',
            default           => null,
        };
    }
}
