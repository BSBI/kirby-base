<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\FathomEvent;
use BSBI\WebBase\helpers\FathomEventOnce;
use InvalidArgumentException;
use Kirby\Cms\App;
use PHPUnit\Framework\TestCase;

/**
 * Tests for FathomEvent and FathomEventOnce: an outcome recorded as a Fathom
 * event from the visitor's browser, once (bsbi-web #1022).
 */
final class FathomEventTest extends TestCase
{
    private static App $kirby;

    public static function setUpBeforeClass(): void
    {
        $dir = sys_get_temp_dir() . '/kirby-base-fathom-events-' . uniqid();
        self::$kirby = new App([
            'roots' => ['index' => $dir, 'content' => $dir . '/content', 'sessions' => $dir . '/sessions'],
        ]);
    }

    public function testTheScriptSendsTheNameAndValueOnceFathomHasLoaded(): void
    {
        $script = (new FathomEvent('Shop purchase', 1250))->script();

        self::assertStringContainsString('window.fathom.trackEvent("Shop purchase", {"_value":1250})', $script);
        // Fathom's script is deferred, so the event waits for the page to load
        self::assertStringContainsString("addEventListener('load'", $script);
        // and an ad blocker that stops Fathom stops the event quietly
        self::assertStringContainsString('if (window.fathom)', $script);
    }

    public function testAnEventWithoutAValueSendsNone(): void
    {
        $script = (new FathomEvent('Event booking'))->script();

        self::assertStringContainsString('window.fathom.trackEvent("Event booking", {})', $script);
    }

    public function testTheNameIsSafeInsideAScriptElement(): void
    {
        $script = (new FathomEvent('A </script><script>alert(1)'))->script();

        self::assertStringNotContainsString('</script>', $script);
    }

    public function testItCanTidyTheAddressSoAReloadDoesNotLookLikeANewOutcome(): void
    {
        $script = (new FathomEvent('Shop purchase', 1250))->script(['status', 'session_id']);

        self::assertStringContainsString('history.replaceState', $script);
        self::assertStringContainsString('["status","session_id"]', $script);
    }

    public function testANameIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FathomEvent('  ');
    }

    public function testAValueCannotBeNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FathomEvent('Refund', -100);
    }

    public function testPoundsBecomePence(): void
    {
        self::assertSame(1250, FathomEvent::pence(12.5));
        self::assertSame(1999, FathomEvent::pence(19.99), 'rounded, not truncated by float error');
        self::assertSame(0, FathomEvent::pence(0.0));
    }

    public function testEachOutcomeIsClaimedOncePerSession(): void
    {
        $once = new FathomEventOnce(self::$kirby->session());

        self::assertTrue($once->claim('order:ABC123'));
        self::assertFalse($once->claim('order:ABC123'), 'a reload');
        self::assertTrue($once->claim('order:XYZ789'), 'another order');

        $again = new FathomEventOnce(self::$kirby->session());
        self::assertFalse($again->claim('order:ABC123'), 'a later request in the same session');
    }

    public function testTheSessionKeepsOnlyRecentClaims(): void
    {
        $once = new FathomEventOnce(self::$kirby->session());
        for ($i = 0; $i < FathomEventOnce::MAX_KEPT + 5; $i++) {
            $once->claim('order:' . $i);
        }

        self::assertLessThanOrEqual(FathomEventOnce::MAX_KEPT, count((array)self::$kirby->session()->get(FathomEventOnce::SESSION_KEY)));
        self::assertFalse($once->claim('order:' . (FathomEventOnce::MAX_KEPT + 4)), 'the newest are still known');
    }
}
