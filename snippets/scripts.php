<?php /** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

use BSBI\WebBase\helpers\AssetVersioner;
use BSBI\WebBase\models\BaseWebPage;

if (!isset($currentPage)) :
    throw new Exception('$currentPage not provided');
endif;

/**
 * @var BaseWebPage $currentPage
 */
$scripts = $currentPage->getScripts();
// Scripts are cached for a year, so each gets a "?v=<mtime>" query that changes when the file does.
$versioner = new AssetVersioner(kirby()->root('index'));
foreach ($scripts as $script) : ?>
    <script src="<?= htmlspecialchars($versioner->versioned($script)) ?>"></script>
<?php endforeach ?>