<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use InvalidArgumentException;

/**
 * A decision about whether an audience may read some content.
 *
 * `Undecided` is a real value, not a missing one: it records that the
 * decision is still open (the strategy's "To decide"). Until it is made it
 * behaves as the site's configured fallback, which is closed by default.
 */
enum AccessDecision: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Undecided = 'undecided';

    /**
     * Read a decision from config or a page field.
     *
     * @param mixed $value the raw value ('open', 'closed' or 'undecided')
     * @param string $context where the value came from, for the error message
     * @return self
     * @throws InvalidArgumentException if the value is not a known decision
     */
    public static function fromConfigValue(mixed $value, string $context): self
    {
        $decision = is_string($value) ? self::tryFrom(strtolower(trim($value))) : null;
        if ($decision === null) {
            throw new InvalidArgumentException(sprintf(
                "%s must be 'open', 'closed' or 'undecided'; got %s",
                $context,
                var_export($value, true)
            ));
        }
        return $decision;
    }

    /**
     * Read a page's decision from its Panel field value.
     *
     * Empty or 'inherit' means the page follows its parent. Anything
     * unrecognised is also treated as inherit, so a bad value in a content
     * file can never take the site down; it just has no effect.
     *
     * @param string $value the field value
     * @return self|null the decision, or null to inherit
     */
    public static function fromPageField(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }
}
