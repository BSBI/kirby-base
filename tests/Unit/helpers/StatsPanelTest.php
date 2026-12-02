<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\StatsPanel;
use PHPUnit\Framework\TestCase;

/**
 * Tests for StatsPanel: who may see the Panel's Stats view.
 */
final class StatsPanelTest extends TestCase
{
    public function testAdminsAndEditorsMaySeeItByDefault(): void
    {
        self::assertTrue(StatsPanel::isAllowed('admin', StatsPanel::DEFAULT_ROLES));
        self::assertTrue(StatsPanel::isAllowed('editor', StatsPanel::DEFAULT_ROLES));
        self::assertFalse(StatsPanel::isAllowed('member', StatsPanel::DEFAULT_ROLES));
        self::assertFalse(StatsPanel::isAllowed(null, StatsPanel::DEFAULT_ROLES));
    }

    public function testRolesComeFromTheFathomOption(): void
    {
        self::assertSame(['admin'], StatsPanel::rolesFromConfig(['panelRoles' => ['admin']]));
        self::assertSame(StatsPanel::DEFAULT_ROLES, StatsPanel::rolesFromConfig([]));
        self::assertSame(StatsPanel::DEFAULT_ROLES, StatsPanel::rolesFromConfig(null));
    }

    public function testThePanelIsOptIn(): void
    {
        self::assertTrue(StatsPanel::isEnabled(['showPanel' => true]));
        self::assertFalse(StatsPanel::isEnabled(['siteId' => 'ABCDEF']));
        self::assertFalse(StatsPanel::isEnabled(null));
    }
}
