<?php
/**
 * Saves the finished days of crawler requests from Cloudflare that aren't
 * saved yet. Cloudflare keeps only about 31 days on the free plan, so run it
 * daily (or at least weekly) from cron, from the site's root folder (the one
 * holding index.php and kirby/):
 *
 *     php site/plugins/kirby-base/bin/cloudflare-crawler-snapshot.php
 *
 * Prints how many days it saved. Needs the site's 'cloudflare' config option
 * with a zoneId and apiToken (documentation/cloudflare.md). Exit codes: 0 done,
 * 1 Cloudflare or config error, 2 run from the wrong folder.
 */

declare(strict_types=1);

use BSBI\WebBase\helpers\CloudflareApiException;
use BSBI\WebBase\helpers\CrawlerTrafficReport;

$root = getcwd();
if ($root === false || !is_file($root . '/kirby/bootstrap.php')) {
    fwrite(STDERR, "Run this from the site's root folder (the one holding kirby/ and index.php).\n");
    exit(2);
}

// Site configs may read the request host; give them one on the command line.
$_SERVER['HTTP_HOST'] ??= 'localhost';
$_SERVER['SERVER_NAME'] ??= 'localhost';

require $root . '/kirby/bootstrap.php';
$kirby = new Kirby\Cms\App();

try {
    $saved = CrawlerTrafficReport::forSite($kirby)->snapshot(new DateTimeImmutable());
    echo "Saved {$saved} day(s) of crawler requests from Cloudflare.\n";
} catch (CloudflareApiException | InvalidArgumentException | RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
