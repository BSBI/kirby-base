<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

/**
 * Answers whether a robots.txt file allows a crawler to fetch a path,
 * following RFC 9309:
 * - a crawler obeys the groups naming its token (case-insensitive), or
 *   failing that the '*' group, never both;
 * - within those rules the longest matching path wins, Allow on a tie;
 * - '*' matches any characters and a final '$' anchors the end;
 * - /robots.txt itself is always allowed.
 *
 * Used to count crawler requests to pages the site asked them to avoid.
 */
final readonly class RobotsTxtMatcher
{
    /**
     * @param array<string, list<array{allow: bool, path: string}>> $groups rules by lower-case token ('*' for all)
     */
    private function __construct(private array $groups)
    {
    }

    /**
     * Parse a robots.txt file.
     *
     * @param string $text the file's contents
     * @return self
     */
    public static function fromText(string $text): self
    {
        $groups = [];
        $agents = [];
        $inRules = false;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim((string)preg_replace('/#.*$/', '', $line));
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'user-agent') {
                if ($inRules) {
                    $agents = [];
                    $inRules = false;
                }
                $agents[] = strtolower($value);
                foreach ($agents as $agent) {
                    $groups[$agent] ??= [];
                }
            } elseif ($field === 'allow' || $field === 'disallow') {
                $inRules = true;
                if ($value === '') {
                    continue;
                }
                foreach ($agents as $agent) {
                    $groups[$agent][] = ['allow' => $field === 'allow', 'path' => $value];
                }
            }
        }
        return new self($groups);
    }

    /**
     * Whether the crawler may fetch the path.
     *
     * @param string $token the crawler's robots.txt token, e.g. 'GPTBot'
     * @param string $path the request path, with any query string
     * @return bool
     */
    public function isAllowed(string $token, string $path): bool
    {
        if ($path === '/robots.txt') {
            return true;
        }
        $rules = $this->groups[strtolower($token)] ?? $this->groups['*'] ?? [];

        $best = null;
        foreach ($rules as $rule) {
            if (!self::matches($rule['path'], $path)) {
                continue;
            }
            $length = strlen($rule['path']);
            if ($best === null || $length > $best['length'] || ($length === $best['length'] && $rule['allow'])) {
                $best = ['length' => $length, 'allow' => $rule['allow']];
            }
        }
        return $best === null || $best['allow'];
    }

    /**
     * @param string $pattern a rule's path, with '*' and '$' as RFC 9309 defines them
     * @param string $path
     * @return bool
     */
    private static function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $pattern = $anchored ? substr($pattern, 0, -1) : $pattern;
        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . ($anchored ? '$' : '') . '#';
        return preg_match($regex, $path) === 1;
    }
}
