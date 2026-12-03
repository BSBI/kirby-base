<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\snippets;

use BSBI\WebBase\helpers\FathomEvent;
use Kirby\Cms\App;
use Kirby\Toolkit\Tpl;
use PHPUnit\Framework\TestCase;

/**
 * The base/fathom-event snippet (bsbi-web #1022): an event's script, only on a
 * site that runs Fathom.
 */
final class FathomEventSnippetTest extends TestCase
{
    private const string SNIPPET = __DIR__ . '/../../../snippets/fathom-event.php';

    private static App $withFathom;
    private static App $withoutFathom;

    public static function setUpBeforeClass(): void
    {
        $dir = sys_get_temp_dir() . '/kirby-base-fathom-event-snippet';
        $roots = ['index' => $dir, 'content' => $dir . '/content'];
        self::$withoutFathom = new App(['roots' => $roots]);
        self::$withFathom = new App(['roots' => $roots, 'options' => ['fathom' => ['siteId' => 'ABCDEF']]]);
    }

    public function testPrintsTheEventsScript(): void
    {
        App::instance(self::$withFathom);

        $html = Tpl::load(self::SNIPPET, ['event' => new FathomEvent('Shop purchase', 1250), 'removeQuery' => ['status']]);

        self::assertStringStartsWith('<script>', trim($html));
        self::assertStringContainsString('trackEvent("Shop purchase", {"_value":1250})', $html);
        self::assertStringContainsString('["status"]', $html);
    }

    public function testPrintsNothingWithoutFathom(): void
    {
        App::instance(self::$withoutFathom);

        self::assertSame('', trim(Tpl::load(self::SNIPPET, ['event' => new FathomEvent('Shop purchase', 1250)])));
    }

    public function testPrintsNothingWithoutAnEvent(): void
    {
        App::instance(self::$withFathom);

        self::assertSame('', trim(Tpl::load(self::SNIPPET, ['event' => null])));
    }
}
