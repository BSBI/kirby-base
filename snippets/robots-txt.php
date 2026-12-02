<?php
/**
 * robots.txt, built from the site's crawler policy.
 *
 * Don't edit rules here: set them in the 'crawlers' config option and the
 * pages' "AI access" tab. See documentation/crawlers.md in kirby-base.
 *
 * Lines from a site's robots-txt-additional snippet still go into the '*'
 * group, for sites that used it before crawler policy was configurable.
 */

declare(strict_types=1);

use BSBI\WebBase\helpers\KirbyInternalHelper;

?>
<?php $additional = snippet('robots-txt-additional', [], true) ?>
<?= (new KirbyInternalHelper())->getRobotsTxt(is_string($additional) ? $additional : '') ?>
