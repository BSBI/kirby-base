<?php
/**
 * A Fathom event, sent from the visitor's browser once Fathom has loaded
 * (bsbi-web #1022). Nothing is printed unless the site runs Fathom (a
 * 'fathom' siteId) and an event is given.
 *
 * Claim the outcome first with FathomEventOnce, so a reload doesn't send it
 * again. See documentation/fathom.md, "Events".
 *
 * Variables: $event, the FathomEvent; $removeQuery (optional), a list of query
 * parameters to take out of the address bar. Both are checked here, because a
 * snippet's variables are whatever its caller passed.
 */

declare(strict_types=1);

use BSBI\WebBase\helpers\FathomEvent;
use BSBI\WebBase\helpers\FathomSettings;

if (!isset($event) || !$event instanceof FathomEvent) :
    return;
endif;
if (FathomSettings::fromConfig(kirby()->option('fathom'))->siteId() === '') :
    return;
endif;

$removeQuery = isset($removeQuery) && is_array($removeQuery)
    ? array_values(array_filter($removeQuery, is_string(...)))
    : [];
?>
<script><?= $event->script($removeQuery) ?></script>
