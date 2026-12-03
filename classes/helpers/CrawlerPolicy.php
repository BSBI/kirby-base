<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use InvalidArgumentException;

/**
 * A site's decisions about automated readers, read from the 'crawlers' config
 * option. See documentation/crawlers.md for the guide to configuring it.
 *
 *     'crawlers' => [
 *         'audiences' => [               // open | closed | undecided
 *             'everyone'     => 'open',
 *             'ai-answering' => 'open',
 *             'ai-training'  => 'undecided',
 *             'seo-tools'    => 'closed',
 *             'scrapers'     => 'closed',
 *         ],
 *         'undecided'      => 'closed',  // how 'undecided' behaves until decided
 *         'bots'           => ['NewBot' => 'ai-training'],  // add or reclassify bots
 *         'botAccess'      => ['SomeBot' => 'closed'],      // one bot, against its audience
 *         'disallowPaths'  => [...],     // technical paths (replaces the defaults)
 *         'protectedPaths' => [...],     // extra paths closed to every crawler
 *         'contentSignal'  => true,      // emit a Content-Signal line
 *         'listRestrictedPages' => true, // false: leave login pages out of robots.txt
 *     ],
 *
 * Two rules hold whatever the config says: no audience is ever more open than
 * Everyone, and pages that need a login or password are never opened to a
 * crawler. By default RobotsTxtBuilder also lists those pages as closed;
 * 'listRestrictedPages' => false leaves them out, so their addresses aren't
 * published (the login still keeps crawlers out).
 */
final readonly class CrawlerPolicy
{
    /**
     * The known bots, by robots.txt token, and the audience each belongs to.
     * Search engines are listed so a site can override one by name; with no
     * override they simply follow the '*' group.
     *
     * Sources: each operator's published crawler documentation. Review this
     * list when the policy is reviewed; sites can add bots in config without
     * waiting for a kirby-base release.
     *
     * @var array<string, CrawlerAudience>
     */
    public const array KNOWN_BOTS = [
        // Everyone: search engines
        'Googlebot'                    => CrawlerAudience::Everyone,
        'Bingbot'                      => CrawlerAudience::Everyone,
        'Applebot'                     => CrawlerAudience::Everyone,
        'DuckDuckBot'                  => CrawlerAudience::Everyone,
        'PetalBot'                     => CrawlerAudience::Everyone,

        // AI answering a question: AI search indexes and fetches made because a person asked
        'OAI-SearchBot'                => CrawlerAudience::AiAnswering,
        'ChatGPT-User'                 => CrawlerAudience::AiAnswering,
        'Claude-SearchBot'             => CrawlerAudience::AiAnswering,
        'Claude-User'                  => CrawlerAudience::AiAnswering,
        'Claude-Web'                   => CrawlerAudience::AiAnswering,
        'PerplexityBot'                => CrawlerAudience::AiAnswering,
        'Perplexity-User'              => CrawlerAudience::AiAnswering,
        'MistralAI-User'               => CrawlerAudience::AiAnswering,
        'Meta-ExternalFetcher'         => CrawlerAudience::AiAnswering,
        'DuckAssistBot'                => CrawlerAudience::AiAnswering,
        'YouBot'                       => CrawlerAudience::AiAnswering,
        'iaskspider/2.0'               => CrawlerAudience::AiAnswering,

        // AI training
        'GPTBot'                       => CrawlerAudience::AiTraining,
        'ClaudeBot'                    => CrawlerAudience::AiTraining,
        'anthropic-ai'                 => CrawlerAudience::AiTraining,
        'Google-Extended'              => CrawlerAudience::AiTraining,
        'Applebot-Extended'            => CrawlerAudience::AiTraining,
        'Meta-ExternalAgent'           => CrawlerAudience::AiTraining,
        'FacebookBot'                  => CrawlerAudience::AiTraining,
        'CCBot'                        => CrawlerAudience::AiTraining,
        'Bytespider'                   => CrawlerAudience::AiTraining,
        'Amazonbot'                    => CrawlerAudience::AiTraining,
        'cohere-ai'                    => CrawlerAudience::AiTraining,
        'cohere-training-data-crawler' => CrawlerAudience::AiTraining,
        'AI2Bot'                       => CrawlerAudience::AiTraining,
        'Ai2Bot-Dolma'                 => CrawlerAudience::AiTraining,
        'PanguBot'                     => CrawlerAudience::AiTraining,
        'Webzio-Extended'              => CrawlerAudience::AiTraining,
        'omgili'                       => CrawlerAudience::AiTraining,
        'omgilibot'                    => CrawlerAudience::AiTraining,
        'Timpibot'                     => CrawlerAudience::AiTraining,
        'ICC-Crawler'                  => CrawlerAudience::AiTraining,
        'VelenPublicWebCrawler'        => CrawlerAudience::AiTraining,
        'Brightbot'                    => CrawlerAudience::AiTraining,

        // SEO and marketing tools
        'AdsBot-Google'                => CrawlerAudience::SeoTools,
        'DataForSeoBot'                => CrawlerAudience::SeoTools,
        'SemrushBot-OCOB'              => CrawlerAudience::SeoTools,
        'SemrushBot-SWA'               => CrawlerAudience::SeoTools,
        'AwarioRssBot'                 => CrawlerAudience::SeoTools,
        'AwarioSmartBot'               => CrawlerAudience::SeoTools,
        'ISSCyberRiskCrawler'          => CrawlerAudience::SeoTools,
        'peer39_crawler'               => CrawlerAudience::SeoTools,
        'magpie-crawler'               => CrawlerAudience::SeoTools,

        // Scrapers and dataset builders
        'Scrapy'                       => CrawlerAudience::Scrapers,
        'img2dataset'                  => CrawlerAudience::Scrapers,
        'Diffbot'                      => CrawlerAudience::Scrapers,
        'Crawlspace'                   => CrawlerAudience::Scrapers,
        'FriendlyCrawler'              => CrawlerAudience::Scrapers,
        'ImagesiftBot'                 => CrawlerAudience::Scrapers,
        'GoogleOther'                  => CrawlerAudience::Scrapers,
        'GoogleOther-Image'            => CrawlerAudience::Scrapers,
        'GoogleOther-Video'            => CrawlerAudience::Scrapers,
    ];

    /**
     * Paths closed to every crawler by default: Kirby internals, the media
     * folder, search results and the login page.
     *
     * The search and login pages are closed as the page itself ('$' ends the
     * match), with a query, and anything below them. A bare '/search' would
     * also close any page whose path merely starts with the word.
     *
     * @var list<string>
     */
    public const array DEFAULT_DISALLOW_PATHS = [
        '/kirby/', '/panel/', '/site/', '/content/', '/media/',
        '/search$', '/search?', '/search/',
        '/login$', '/login?', '/login/',
    ];

    /**
     * Each audience's decision when the site's config doesn't give one.
     *
     * @var array<string, AccessDecision>
     */
    private const array DEFAULT_AUDIENCES = [
        'everyone'     => AccessDecision::Open,
        'ai-answering' => AccessDecision::Closed,
        'ai-training'  => AccessDecision::Closed,
        'seo-tools'    => AccessDecision::Closed,
        'scrapers'     => AccessDecision::Closed,
    ];

    /**
     * @param array<string, AccessDecision> $audiences decision per audience value
     * @param AccessDecision $undecided how an undecided decision behaves (Open or Closed)
     * @param array<string, CrawlerAudience> $bots the bot list in output order
     * @param array<string, AccessDecision> $botAccess per-bot overrides
     * @param list<string> $disallowPaths paths closed to every crawler
     * @param bool $emitContentSignal whether to emit a Content-Signal line
     * @param bool $listRestrictedPages whether pages needing a login are listed as closed
     */
    private function __construct(
        private array $audiences,
        private AccessDecision $undecided,
        private array $bots,
        private array $botAccess,
        private array $disallowPaths,
        private bool $emitContentSignal,
        private bool $listRestrictedPages = true,
    ) {
    }

    /**
     * Build a policy from the 'crawlers' config option.
     *
     * Config is checked strictly: a typo should fail in development rather
     * than quietly publish a robots.txt nobody intended.
     *
     * @param array<mixed> $config the 'crawlers' option value
     * @return self
     * @throws InvalidArgumentException if any part of the config is not valid
     */
    public static function fromConfig(array $config): self
    {
        $audiences = self::DEFAULT_AUDIENCES;
        foreach (self::arrayOption($config, 'audiences') as $key => $value) {
            $audience = self::audienceFromKey($key, 'crawlers.audiences');
            $audiences[$audience->value] = AccessDecision::fromConfigValue(
                $value,
                "crawlers.audiences.{$audience->value}"
            );
        }

        $undecided = AccessDecision::fromConfigValue($config['undecided'] ?? 'closed', 'crawlers.undecided');
        if ($undecided === AccessDecision::Undecided) {
            throw new InvalidArgumentException("crawlers.undecided must be 'open' or 'closed'");
        }

        $bots = self::KNOWN_BOTS;
        foreach (self::arrayOption($config, 'bots') as $token => $audienceKey) {
            $token = self::botToken($token, 'crawlers.bots');
            $bots[$token] = self::audienceFromKey($audienceKey, "crawlers.bots.{$token}");
        }

        $botAccess = [];
        foreach (self::arrayOption($config, 'botAccess') as $token => $value) {
            $token = self::botToken($token, 'crawlers.botAccess');
            $botAccess[$token] = AccessDecision::fromConfigValue($value, "crawlers.botAccess.{$token}");
        }

        $disallow = array_key_exists('disallowPaths', $config)
            ? self::paths(self::arrayOption($config, 'disallowPaths'), 'crawlers.disallowPaths')
            : self::DEFAULT_DISALLOW_PATHS;
        $protected = self::paths(self::arrayOption($config, 'protectedPaths'), 'crawlers.protectedPaths');

        return new self(
            $audiences,
            $undecided,
            $bots,
            $botAccess,
            array_values(array_unique([...$disallow, ...$protected])),
            ($config['contentSignal'] ?? true) !== false,
            self::listRestrictedPagesOption($config),
        );
    }

    /**
     * @param array<mixed> $config
     * @return bool
     * @throws InvalidArgumentException if the option is set to anything but true or false
     */
    private static function listRestrictedPagesOption(array $config): bool
    {
        $value = $config['listRestrictedPages'] ?? true;
        if (!is_bool($value)) {
            throw new InvalidArgumentException('crawlers.listRestrictedPages must be true or false');
        }
        return $value;
    }

    /**
     * Whether pages needing a login or password are listed in robots.txt as
     * closed. When not, they are still never given an Allow line.
     *
     * @return bool
     */
    public function listsRestrictedPages(): bool
    {
        return $this->listRestrictedPages;
    }

    /**
     * The site's raw decision for an audience, before 'undecided' is resolved.
     *
     * @param CrawlerAudience $audience
     * @return AccessDecision
     */
    public function decisionFor(CrawlerAudience $audience): AccessDecision
    {
        return $this->audiences[$audience->value];
    }

    /**
     * Whether an audience may read the site, by default.
     *
     * @param CrawlerAudience $audience
     * @return bool
     */
    public function isOpenFor(CrawlerAudience $audience): bool
    {
        return $this->resolve($this->decisionFor($audience), $audience);
    }

    /**
     * Turn a decision into open (true) or closed (false) for an audience:
     * 'undecided' takes the configured fallback, and nothing is more open
     * than Everyone.
     *
     * @param AccessDecision $decision
     * @param CrawlerAudience $audience
     * @return bool
     */
    public function resolve(AccessDecision $decision, CrawlerAudience $audience): bool
    {
        if ($audience !== CrawlerAudience::Everyone && !$this->isOpenFor(CrawlerAudience::Everyone)) {
            return false;
        }
        if ($decision === AccessDecision::Undecided) {
            $decision = $this->undecided;
        }
        return $decision === AccessDecision::Open;
    }

    /**
     * Every known bot and its audience, in output order.
     *
     * @return array<string, CrawlerAudience>
     */
    public function bots(): array
    {
        return $this->bots;
    }

    /**
     * A per-bot override, if the site set one.
     *
     * @param string $token the bot's robots.txt token
     * @return AccessDecision|null
     */
    public function botAccessFor(string $token): ?AccessDecision
    {
        return $this->botAccess[$token] ?? null;
    }

    /**
     * Paths closed to every crawler: the technical paths plus protected paths.
     *
     * @return list<string>
     */
    public function disallowPaths(): array
    {
        return $this->disallowPaths;
    }

    /**
     * The Content-Signal value stating the site's default decisions, e.g.
     * 'search=yes, ai-input=yes, ai-train=no'. Undecided audiences are left
     * out, which the convention reads as "no preference stated".
     *
     * @return string|null null when switched off or nothing is decided
     */
    public function contentSignal(): ?string
    {
        if (!$this->emitContentSignal) {
            return null;
        }
        $signalAudiences = [
            'search'   => CrawlerAudience::Everyone,
            'ai-input' => CrawlerAudience::AiAnswering,
            'ai-train' => CrawlerAudience::AiTraining,
        ];
        $signals = [];
        foreach ($signalAudiences as $signal => $audience) {
            if ($this->decisionFor($audience) !== AccessDecision::Undecided) {
                $signals[] = $signal . '=' . ($this->isOpenFor($audience) ? 'yes' : 'no');
            }
        }
        return $signals === [] ? null : implode(', ', $signals);
    }

    /**
     * @param array<mixed> $config
     * @param string $key
     * @return array<mixed>
     * @throws InvalidArgumentException if the option is present but not an array
     */
    private static function arrayOption(array $config, string $key): array
    {
        $value = $config[$key] ?? [];
        if (!is_array($value)) {
            throw new InvalidArgumentException("crawlers.{$key} must be an array");
        }
        return $value;
    }

    /**
     * @param mixed $key
     * @param string $context
     * @return CrawlerAudience
     * @throws InvalidArgumentException if the key is not a known audience
     */
    private static function audienceFromKey(mixed $key, string $context): CrawlerAudience
    {
        $audience = is_string($key) ? CrawlerAudience::tryFrom($key) : null;
        if ($audience === null) {
            $known = implode(', ', array_map(
                static fn (CrawlerAudience $a): string => $a->value,
                CrawlerAudience::cases()
            ));
            throw new InvalidArgumentException(sprintf(
                '%s: unknown audience %s (expected one of %s)',
                $context,
                var_export($key, true),
                $known
            ));
        }
        return $audience;
    }

    /**
     * @param mixed $token
     * @param string $context
     * @return string
     * @throws InvalidArgumentException if the token is empty or contains whitespace
     */
    private static function botToken(mixed $token, string $context): string
    {
        if (!is_string($token) || preg_match('/^[^\s:#]+$/', $token) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '%s: %s is not a valid robots.txt user-agent token (no spaces, colons or #)',
                $context,
                var_export($token, true)
            ));
        }
        return $token;
    }

    /**
     * @param array<mixed> $paths
     * @param string $context
     * @return list<string>
     * @throws InvalidArgumentException if a path does not start with '/' or contains whitespace
     */
    private static function paths(array $paths, string $context): array
    {
        $checked = [];
        foreach ($paths as $path) {
            if (!is_string($path) || preg_match('/^\/\S*$/', $path) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    "%s: %s must be a URL path starting with '/'",
                    $context,
                    var_export($path, true)
                ));
            }
            $checked[] = $path;
        }
        return $checked;
    }
}
