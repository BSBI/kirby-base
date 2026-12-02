<?php

/**
 * Fathom Analytics API access, for the AI referral report and the Panel's
 * Stats area. Copy this file into the site as site/config/fathom.example.php
 * (committed), and as site/config/fathom.php (gitignored) on each server
 * that needs the figures, with the token filled in.
 *
 * Create the token in Fathom: Settings → API (app.usefathom.com/api) → Add new.
 * Give it "Read some sites" access to this site only, so a leaked token can
 * read nothing else and change nothing. The token is shown once.
 *
 * The site ID isn't secret and belongs in the committed config.php, not here.
 *
 * Guide: site/plugins/kirby-base/documentation/fathom.md
 */

return [
    'apiToken' => '',
];
