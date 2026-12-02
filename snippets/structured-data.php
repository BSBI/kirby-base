<?php
/**
 * The page's schema.org graph: what the page is, the site it belongs to and
 * who published it, so search engines and AI tools can credit and link to it.
 * Built in KirbyBaseHelper from the 'publisher' and 'structuredData' config
 * options; see documentation/attribution.md. encodeJsonLd() hex-escapes <, >
 * and & so a field value cannot break out of the script element.
 */

declare(strict_types=1);

use BSBI\WebBase\helpers\SiteIdentity;
use BSBI\WebBase\models\BaseWebPage;

if (!isset($currentPage) || !$currentPage instanceof BaseWebPage) :
    return;
endif;

$pageJsonLd = $currentPage->getPageJsonLd();
if ($pageJsonLd === []) :
    return;
endif;
?>
    <script type="application/ld+json">
    <?= SiteIdentity::encodeJsonLd($pageJsonLd) ?>
    </script>
