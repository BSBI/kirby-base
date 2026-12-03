<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use Kirby\Session\Session;

/**
 * Remembers, in the visitor's session, which outcomes have already been sent
 * to Fathom, so reloading a success page doesn't count the outcome twice.
 *
 * Keys name the outcome, e.g. 'order:' . $orderId. They stay on the server, in
 * the session: unlike event names they may identify an order.
 */
final readonly class FathomEventOnce
{
    public const string SESSION_KEY = 'kirby-base.fathom-events';

    /** How many keys a session keeps: plenty for one visit, and the session stays small. */
    public const int MAX_KEPT = 50;

    /**
     * @param Session $session the visitor's session
     */
    public function __construct(private Session $session)
    {
    }

    /**
     * Claim an outcome for sending.
     *
     * @param string $key the outcome, e.g. 'order:ABC123'
     * @return bool true the first time in this session, false after that
     */
    public function claim(string $key): bool
    {
        $kept = $this->session->data()->get(self::SESSION_KEY, []);
        $kept = is_array($kept) ? array_values(array_filter($kept, is_string(...))) : [];
        if (in_array($key, $kept, true)) {
            return false;
        }
        $kept[] = $key;
        $this->session->data()->set(self::SESSION_KEY, array_slice($kept, -self::MAX_KEPT));
        return true;
    }
}
