<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\FathomSettings;
use PHPUnit\Framework\TestCase;

/**
 * Tests for FathomSettings: reading the 'fathom' config option.
 */
final class FathomSettingsTest extends TestCase
{
    public function testReadsTheDashboardUrl(): void
    {
        $settings = FathomSettings::fromConfig(['dashboardUrl' => ' https://app.usefathom.com/share/abc/docs ']);

        self::assertSame('https://app.usefathom.com/share/abc/docs', $settings->dashboardUrl());
    }

    public function testWithoutADashboardUrlItIsEmpty(): void
    {
        self::assertSame('', FathomSettings::fromConfig(['siteId' => 'ABCDEF'])->dashboardUrl());
        self::assertSame('', FathomSettings::fromConfig(null)->dashboardUrl());
    }

    public function testADashboardUrlThatIsNotAWebAddressIsIgnored(): void
    {
        self::assertSame('', FathomSettings::fromConfig(['dashboardUrl' => 'javascript:alert(1)'])->dashboardUrl());
        self::assertSame('', FathomSettings::fromConfig(['dashboardUrl' => 'app.usefathom.com'])->dashboardUrl());
        self::assertSame('', FathomSettings::fromConfig(['dashboardUrl' => ['x']])->dashboardUrl());
    }
}
