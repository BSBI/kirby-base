<?php
/**
 * Prints the monthly figures for visits arriving from AI tools, from Fathom.
 *
 * Run from the site's root folder (the one holding index.php and kirby/):
 *
 *     php site/plugins/kirby-base/bin/fathom-ai-report.php 2026-09 2026-11
 *     php site/plugins/kirby-base/bin/fathom-ai-report.php 2026-11 --csv >> ai-referrals.csv
 *
 * Arguments: a first month and, optionally, a last month (YYYY-MM). --csv
 * prints one row per figure instead of a readable report. Needs the site's
 * 'fathom' config option with a siteId and apiToken (documentation/fathom.md).
 */

declare(strict_types=1);

use BSBI\WebBase\helpers\AiReferralReport;
use BSBI\WebBase\helpers\FathomApiException;
use BSBI\WebBase\models\AiReferralMonth;

$root = getcwd();
if ($root === false || !is_file($root . '/kirby/bootstrap.php')) {
    fwrite(STDERR, "Run this from the site's root folder (the one holding kirby/ and index.php).\n");
    exit(2);
}

$args = array_slice($argv, 1);
$csv = in_array('--csv', $args, true);
$months = array_values(array_filter($args, static fn (string $a): bool => preg_match('/^\d{4}-\d{2}$/', $a) === 1));
if ($months === []) {
    fwrite(STDERR, "Usage: php site/plugins/kirby-base/bin/fathom-ai-report.php YYYY-MM [YYYY-MM] [--csv]\n");
    exit(2);
}

// Site configs may read the request host; give them one on the command line.
$_SERVER['HTTP_HOST'] ??= 'localhost';
$_SERVER['SERVER_NAME'] ??= 'localhost';

require $root . '/kirby/bootstrap.php';
$kirby = new Kirby\Cms\App();

$first = new DateTimeImmutable($months[0] . '-01');
$last = new DateTimeImmutable(($months[1] ?? $months[0]) . '-01');
if ($last < $first) {
    fwrite(STDERR, "The last month is before the first.\n");
    exit(2);
}

try {
    $report = AiReferralReport::forSite($kirby);
    $takenOn = date('Y-m-d');
    if ($csv) {
        echo "taken_on,month,measure,source,visits,total_visits\n";
    }
    for ($month = $first; $month <= $last; $month = $month->modify('+1 month')) {
        $figures = $report->forMonth((int)$month->format('Y'), (int)$month->format('n'));
        echo $csv ? csvRows($figures, $takenOn) : readable($figures);
    }
} catch (FathomApiException | InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

/**
 * One CSV row per figure, for appending to a tracker.
 *
 * @param AiReferralMonth $m
 * @param string $takenOn
 * @return string
 */
function csvRows(AiReferralMonth $m, string $takenOn): string
{
    $rows = [];
    $add = static function (string $measure, string $source, int $visits) use (&$rows, $m, $takenOn): void {
        $rows[] = implode(',', [$takenOn, $m->getMonth(), $measure, '"' . str_replace('"', '""', $source) . '"',
            $visits, $m->getTotalVisits()]);
    };
    foreach ($m->getAiDomainVisits() as $domain => $visits) {
        $add('ai-domain', $domain, $visits);
    }
    foreach ($m->getAiSourceVisits() as $source => $visits) {
        $add('fathom-ai-source', $source, $visits);
    }
    $add('utm', 'chatgpt.com', $m->getChatGptTaggedVisits());
    foreach ($m->getSearchVisits() as $engine => $visits) {
        $add('search', $engine, $visits);
    }
    foreach ($m->getAiLandingPages() as $path => $visits) {
        $add('ai-landing-page', $path, $visits);
    }
    return implode("\n", $rows) . "\n";
}

/**
 * A readable summary of one month.
 *
 * @param AiReferralMonth $m
 * @return string
 */
function readable(AiReferralMonth $m): string
{
    $out = sprintf(
        "\n%s  total visits %d | from AI tools: %d by domain list (%.2f%%), %d by Fathom's classification\n",
        $m->getMonth(),
        $m->getTotalVisits(),
        $m->getAiVisitsByDomain(),
        $m->getAiSharePercent(),
        $m->getAiVisitsByFathom()
    );
    $section = static function (string $title, array $values): string {
        $lines = "  {$title}\n";
        if ($values === []) {
            return $lines . "    (none)\n";
        }
        foreach ($values as $name => $visits) {
            $lines .= sprintf("    %-32s %6d\n", $name, $visits);
        }
        return $lines;
    };
    $out .= $section('AI tool domains', $m->getAiDomainVisits());
    $out .= $section("Fathom's AI classification", $m->getAiSourceVisits());
    $out .= $section('Tagged utm_source=chatgpt.com', ['chatgpt.com' => $m->getChatGptTaggedVisits()]);
    $out .= $section('Search engines (for comparison)', $m->getSearchVisits());
    $out .= $section('Top pages from AI tools', $m->getAiLandingPages());
    return $out;
}
