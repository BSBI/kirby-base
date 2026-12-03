<?php

declare(strict_types=1);

namespace BSBI\WebBase\helpers;

use InvalidArgumentException;

/**
 * An outcome to record as a Fathom event: a purchase, a booking, a sign-up.
 *
 * Fathom takes events only from the visitor's browser, so this writes the
 * script that sends it. The tracking script loads with `defer`, so the event
 * waits for the page's load event; if an ad blocker stopped Fathom, nothing
 * happens. Use FathomEventOnce so a reload doesn't count the outcome again,
 * and print it with the `base/fathom-event` snippet. See documentation/fathom.md,
 * "Events".
 *
 * Names and values must never carry personal data: no order IDs, names or
 * email addresses. Fathom shows the name as given, and groups by it.
 */
final readonly class FathomEvent
{
    /**
     * @param string $name what happened, e.g. 'Shop purchase'
     * @param int|null $valuePence its value in pence (Fathom's site currency), or null for none
     * @throws InvalidArgumentException if the name is empty or the value negative
     */
    public function __construct(public string $name, public ?int $valuePence = null)
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A Fathom event needs a name');
        }
        if ($valuePence !== null && $valuePence < 0) {
            throw new InvalidArgumentException('A Fathom event value cannot be negative');
        }
    }

    /**
     * An amount in pounds (or the site's currency) as whole pence.
     *
     * @param float $amount
     * @return int
     */
    public static function pence(float $amount): int
    {
        return (int)round($amount * 100);
    }

    /**
     * The JavaScript that sends the event, for a <script> element.
     *
     * @param list<string> $removeQuery query parameters to take out of the address bar, so a
     *        reload or a bookmark of the page doesn't look like the outcome happening again
     * @return string
     */
    public function script(array $removeQuery = []): string
    {
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        $name = json_encode(trim($this->name), $flags);
        $options = json_encode($this->valuePence === null ? new \stdClass() : ['_value' => $this->valuePence], $flags);

        $script = "(function () {\n"
            . "  var send = function () { if (window.fathom) { window.fathom.trackEvent({$name}, {$options}); } };\n"
            . "  if (document.readyState === 'complete') { send(); } else { window.addEventListener('load', send); }\n";
        if ($removeQuery !== []) {
            $params = json_encode($removeQuery, $flags);
            $script .= "  var url = new URL(window.location.href);\n"
                . "  {$params}.forEach(function (p) { url.searchParams.delete(p); });\n"
                . "  window.history.replaceState(window.history.state, '', url.toString());\n";
        }
        return $script . '})();';
    }
}
