<?php
/**
 * The Fathom Analytics tracking script.
 *
 * The site ID comes from $dataSite if passed, otherwise from the 'fathom'
 * config option's siteId (see documentation/fathom.md). Without either,
 * nothing is output.
 */

declare(strict_types=1);

use BSBI\WebBase\helpers\FathomSettings;

if (!isset($dataSite) || !is_string($dataSite) || $dataSite === '') :
    $dataSite = FathomSettings::fromConfig(kirby()->option('fathom'))->siteId();
endif;

if ($dataSite === '') :
    return;
endif;
?>
<script src="https://cdn.usefathom.com/script.js"
        data-site="<?= htmlspecialchars($dataSite, ENT_QUOTES) ?>" defer></script>
