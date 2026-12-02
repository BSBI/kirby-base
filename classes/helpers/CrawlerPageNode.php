<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

/**
 * One page as robots.txt needs to see it: its paths, its parent, its own
 * AI decisions (null = same as its parent) and whether it is restricted to
 * logged-in users or a password.
 *
 * Built from Kirby pages by CrawlerPageScanner; kept free of Kirby so
 * RobotsTxtBuilder can be tested on plain values.
 */
final readonly class CrawlerPageNode
{
    /**
     * @param string $path the page's URL path, e.g. '/guides/recording'; a home page's path
     *        ends in '/' ('/' at the site root)
     * @param string $mediaPath the URL path prefix of the page's files, e.g. '/media/pages/guides/recording/'
     * @param string|null $parentPath the parent page's path, or null for a top-level page
     * @param AccessDecision|null $aiAnswering the page's own "AI answering a question" decision
     * @param AccessDecision|null $aiTraining the page's own "AI training" decision
     * @param bool $restricted true if the page needs a role or a password to read
     */
    public function __construct(
        public string $path,
        public string $mediaPath,
        public ?string $parentPath,
        public ?AccessDecision $aiAnswering,
        public ?AccessDecision $aiTraining,
        public bool $restricted,
    ) {
    }

    /**
     * The page's own decision for an audience.
     *
     * @param CrawlerAudience $audience
     * @return AccessDecision|null null if the page follows its parent
     */
    public function decisionFor(CrawlerAudience $audience): ?AccessDecision
    {
        return match ($audience) {
            CrawlerAudience::AiAnswering => $this->aiAnswering,
            CrawlerAudience::AiTraining  => $this->aiTraining,
            default                      => null,
        };
    }
}
