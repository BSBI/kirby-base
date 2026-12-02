<?php

/**
 * Cloudflare API access, for the crawler figures in the Panel's Stats area.
 * Copy this file into the site as site/config/cloudflare.example.php
 * (committed), and as site/config/cloudflare.php (gitignored) on each server,
 * with the token filled in.
 *
 * Create the token in Cloudflare: My Profile → API Tokens → Create Token →
 * Custom token.
 * - Permissions: Analytics & Logs → Analytics → Read, nothing else
 *   ("Zone → Read" is zone management, not traffic figures).
 * - Zone resources: the site's zone only. A leaked token can then only read
 *   that zone's analytics. The token is shown once.
 *
 * A zone often covers several sites (bsbi.org covers every BSBI subdomain),
 * so one token can serve all of them.
 *
 * The zone ID isn't secret and belongs in the committed config.php, not here.
 *
 * Guide: site/plugins/kirby-base/documentation/cloudflare.md
 */

return [
    'apiToken' => '',
];
