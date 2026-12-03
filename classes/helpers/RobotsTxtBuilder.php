<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

/**
 * Writes robots.txt from a CrawlerPolicy and the site's pages.
 *
 * How robots.txt is read shapes the output (RFC 9309):
 * - a bot obeys only the most specific group naming it, ignoring '*', so every
 *   specific group repeats the paths closed to everyone;
 * - within a group the longest matching path wins, so a page can be opened
 *   (Allow) under a closed site or closed parent, and closed (Disallow) under
 *   an open one, with its descendants following by prefix.
 *
 * Bots that would get the same rules as '*' get no group, which keeps the
 * file short and lets unknown bots and search engines share the '*' rules.
 */
final readonly class RobotsTxtBuilder
{
    /**
     * @param CrawlerPolicy $policy the site's crawler decisions
     */
    public function __construct(private CrawlerPolicy $policy)
    {
    }

    /**
     * Build the robots.txt text.
     *
     * @param list<CrawlerPageNode> $nodes every public page, parents before children
     * @param string $sitemapUrl absolute URL of sitemap.xml
     * @param string $additionalRules extra lines for the '*' group (the legacy robots-txt-additional snippet)
     * @param bool $siteRestricted true if the whole site needs a login
     * @return string
     */
    public function build(
        array $nodes,
        string $sitemapUrl,
        string $additionalRules = '',
        bool $siteRestricted = false
    ): string {
        $header = "# Generated from this site's crawler policy.\n"
            . '# See documentation/crawlers.md in kirby-base.';

        if ($siteRestricted || !$this->policy->isOpenFor(CrawlerAudience::Everyone)) {
            return $header . "\n\nUser-agent: *\nDisallow: /\n";
        }

        [$restrictedPaths, $commonDisallows] = $this->commonDisallows($nodes);

        $pageRules = [];
        foreach ([CrawlerAudience::AiAnswering, CrawlerAudience::AiTraining] as $audience) {
            $pageRules[$audience->value] = $this->pageRules($audience, $nodes, $restrictedPaths);
        }

        $blocks = [$header, $this->wildcardGroup($commonDisallows, $additionalRules)];
        foreach ($this->botGroups($commonDisallows, $pageRules) as $group) {
            $blocks[] = implode("\n", [
                '# ' . $group['label'],
                ...array_map(static fn (string $bot): string => 'User-agent: ' . $bot, $group['bots']),
                ...$group['lines'],
            ]);
        }
        $blocks[] = 'Sitemap: ' . $sitemapUrl;

        return implode("\n\n", $blocks) . "\n";
    }

    /**
     * The paths closed to every crawler: configured paths, then each
     * restricted page (topmost only, as descendants follow by prefix) unless
     * the site has chosen not to list them.
     *
     * @param list<CrawlerPageNode> $nodes
     * @return array{0: array<string, true>, 1: list<string>} restricted page paths, and Disallow lines
     */
    private function commonDisallows(array $nodes): array
    {
        $restricted = [];
        $lines = array_map(static fn (string $path): string => 'Disallow: ' . $path, $this->policy->disallowPaths());

        foreach ($nodes as $node) {
            $parentRestricted = $node->parentPath !== null && isset($restricted[$node->parentPath]);
            if (!$node->restricted && !$parentRestricted) {
                continue;
            }
            $restricted[$node->path] = true;
            if (!$parentRestricted && $this->policy->listsRestrictedPages()) {
                foreach ($this->patterns($node) as $pattern) {
                    $lines[] = 'Disallow: ' . $pattern;
                }
            }
        }

        return [$restricted, array_values(array_unique($lines))];
    }

    /**
     * The pages whose decision for an audience differs from what robots.txt
     * would already give them (the site default, or the nearest covering rule).
     *
     * @param CrawlerAudience $audience
     * @param list<CrawlerPageNode> $nodes
     * @param array<string, true> $restrictedPaths
     * @return list<array{node: CrawlerPageNode, open: bool}>
     */
    private function pageRules(CrawlerAudience $audience, array $nodes, array $restrictedPaths): array
    {
        $siteOpen = $this->policy->isOpenFor($audience);
        $effective = [];
        $rules = [];
        $rulesByPath = [];

        foreach ($nodes as $node) {
            if (isset($restrictedPaths[$node->path])) {
                continue;
            }
            $parentOpen = $node->parentPath !== null && isset($effective[$node->parentPath])
                ? $effective[$node->parentPath]
                : $siteOpen;
            $own = $node->decisionFor($audience);
            $open = $own === null ? $parentOpen : $this->policy->resolve($own, $audience);
            $effective[$node->path] = $open;

            if ($open !== $this->coveredDecision($node->path, $rulesByPath, $siteOpen)) {
                $rules[] = ['node' => $node, 'open' => $open];
                $rulesByPath[$node->path] = $open;
            }
        }

        return $rules;
    }

    /**
     * What robots.txt already says for a path: the longest rule covering it,
     * or the site default.
     *
     * @param string $path
     * @param array<string, bool> $rulesByPath
     * @param bool $siteOpen
     * @return bool
     */
    private function coveredDecision(string $path, array $rulesByPath, bool $siteOpen): bool
    {
        $best = null;
        foreach ($rulesByPath as $rulePath => $open) {
            // A path ending in '/' is a home page: its rule covers only itself.
            $covers = $path === $rulePath
                || (!str_ends_with($rulePath, '/') && str_starts_with($path, $rulePath . '/'));
            if ($covers && ($best === null || strlen($rulePath) > strlen($best))) {
                $best = $rulePath;
            }
        }
        return $best === null ? $siteOpen : $rulesByPath[$best];
    }

    /**
     * @param list<string> $commonDisallows
     * @param string $additionalRules
     * @return string
     */
    private function wildcardGroup(array $commonDisallows, string $additionalRules): string
    {
        $lines = ['# Everyone, including search engines and any bot not named below', 'User-agent: *'];
        $signal = $this->policy->contentSignal();
        if ($signal !== null) {
            $lines[] = 'Content-Signal: ' . $signal;
        }
        array_push($lines, ...$commonDisallows);
        foreach (explode("\n", $additionalRules) as $line) {
            if (trim($line) !== '') {
                $lines[] = trim($line);
            }
        }
        return implode("\n", $lines);
    }

    /**
     * One group per audience (and per individual override) whose rules differ
     * from '*', with its bots listed together.
     *
     * @param list<string> $commonDisallows
     * @param array<string, list<array{node: CrawlerPageNode, open: bool}>> $pageRules
     * @return list<array{label: string, bots: list<string>, lines: list<string>}>
     */
    private function botGroups(array $commonDisallows, array $pageRules): array
    {
        $groups = [];
        foreach ($this->policy->bots() as $bot => $audience) {
            $override = $this->policy->botAccessFor($bot);
            if ($override !== null) {
                if ($this->policy->resolve($override, $audience)) {
                    continue;
                }
                $label = $audience->label() . ': closed for these bots individually';
                $lines = ['Disallow: /'];
            } else {
                $lines = $this->audienceLines($audience, $commonDisallows, $pageRules[$audience->value] ?? []);
                if ($lines === null) {
                    continue;
                }
                $label = $audience->label() . ' (' . $this->statusLabel($audience) . ')';
            }

            $key = $label . "\n" . implode("\n", $lines);
            $groups[$key] ??= ['label' => $label, 'bots' => [], 'lines' => $lines];
            $groups[$key]['bots'][] = $bot;
        }
        return array_values($groups);
    }

    /**
     * How an audience's site-wide decision reads in the group comment, keeping
     * "to decide" visible rather than reporting only its effect.
     *
     * @param CrawlerAudience $audience
     * @return string e.g. 'allowed', 'not allowed' or 'to decide, treated as not allowed'
     */
    private function statusLabel(CrawlerAudience $audience): string
    {
        $effect = $this->policy->isOpenFor($audience) ? 'allowed' : 'not allowed';
        return $this->policy->decisionFor($audience) === AccessDecision::Undecided
            ? 'to decide, treated as ' . $effect
            : $effect;
    }

    /**
     * The rules for an audience's bots, or null if '*' already says the same.
     *
     * @param CrawlerAudience $audience
     * @param list<string> $commonDisallows
     * @param list<array{node: CrawlerPageNode, open: bool}> $rules
     * @return list<string>|null
     */
    private function audienceLines(CrawlerAudience $audience, array $commonDisallows, array $rules): ?array
    {
        if ($audience === CrawlerAudience::Everyone) {
            return null;
        }
        $siteOpen = $this->policy->isOpenFor($audience);
        $opensAnything = array_filter($rules, static fn (array $rule): bool => $rule['open']) !== [];

        if (!$siteOpen && !$opensAnything) {
            return ['Disallow: /'];
        }
        if ($siteOpen && $rules === []) {
            return null;
        }

        $lines = $siteOpen ? [] : ['Disallow: /'];
        array_push($lines, ...$commonDisallows);
        foreach ($rules as $rule) {
            foreach ($this->patterns($rule['node']) as $pattern) {
                if ($rule['open'] && $this->isUnderConfiguredDisallow($pattern)) {
                    continue;
                }
                $lines[] = ($rule['open'] ? 'Allow: ' : 'Disallow: ') . $pattern;
            }
        }
        return $lines;
    }

    /**
     * The robots.txt patterns covering a page, its descendants and its files.
     * '$' anchors the page itself so '/keys' doesn't also match '/keys-old'.
     * A home page's path ends in '/' and covers only itself, since the site's
     * other pages are not under its URL.
     *
     * @param CrawlerPageNode $node
     * @return list<string>
     */
    private function patterns(CrawlerPageNode $node): array
    {
        $pagePatterns = str_ends_with($node->path, '/') ? [$node->path . '$'] : [$node->path . '$', $node->path . '/'];
        return [...$pagePatterns, $node->mediaPath];
    }

    /**
     * Whether an Allow would reopen a path the site closes to every crawler.
     *
     * @param string $pattern
     * @return bool
     */
    private function isUnderConfiguredDisallow(string $pattern): bool
    {
        foreach ($this->policy->disallowPaths() as $path) {
            if (str_starts_with($pattern, $path)) {
                return true;
            }
        }
        return false;
    }
}
