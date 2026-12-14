<?php

declare(strict_types=1);

namespace BSBI\WebBase\Tests\Unit\helpers;

use BSBI\WebBase\helpers\EmailSender;
use BSBI\WebBase\helpers\ScheduledPublishService;
use DateTimeImmutable;
use DateTimeZone;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Data\Yaml;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ScheduledPublishService.
 *
 * The queue lives in the site's `scheduled` structure field; the service owns
 * every transition in and out of it. The load-bearing property (the bug that
 * prompted the extraction) is that an entry only leaves the queue when it has
 * been RESOLVED — published, or found already listed. Half-filled rows an
 * editor is still working on must survive every run.
 *
 * The clock is injected into run(), so "due" and "future" are exact. All test
 * times use the service's default Europe/London timezone.
 *
 * Two fabricated users (`editor-a`, `editor-b`) exist so `scheduledBy`
 * capture can be tested against a real impersonated session rather than the
 * 'kirby' system pseudo-user used for admin-level scaffolding (createDraft,
 * setQueue). A test App is built directly (not via KirbyTestEnvironment)
 * because it needs users defined in-memory and its own templates root.
 */
final class ScheduledPublishServiceTest extends TestCase
{
    private static App $kirby;

    /** A moment the tests treat as "now". */
    private static DateTimeImmutable $now;

    public static function setUpBeforeClass(): void
    {
        $root = sys_get_temp_dir() . '/kirby-base-scheduled-publish-' . uniqid();
        mkdir($root . '/content', 0777, true);
        mkdir($root . '/cache', 0777, true);

        self::$kirby = new App([
            'roots' => [
                'index'   => $root,
                'content' => $root . '/content',
                'cache'   => $root . '/cache',
            ],
            'users' => [
                ['id' => 'editor-a', 'email' => 'editor-a@example.org', 'role' => 'admin'],
                ['id' => 'editor-b', 'email' => 'editor-b@example.org', 'role' => 'admin'],
            ],
            'options' => [
                'defaultEmail' => 'noreply@example.org',
            ],
            // A required field: a draft that leaves it empty cannot be
            // published, as Kirby refuses to list a page with errors.
            'blueprints' => [
                'pages/strict' => [
                    'fields' => [
                        'summary' => ['type' => 'text', 'label' => 'Summary', 'required' => true],
                    ],
                ],
            ],
        ]);

        self::$now = new DateTimeImmutable('2026-09-03 12:00:00', new DateTimeZone('Europe/London'));
    }

    protected function setUp(): void
    {
        $this->setQueue([]);
        $this->setHistory([]);
    }

    public function testDueEntryPublishesPageAndLeavesQueue(): void
    {
        $page = $this->createDraft('due-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);

        $result = $this->service()->run(self::$now);

        $this->assertTrue($this->refreshed($page)->isListed());
        $this->assertCount(0, $this->queueRows());
        $this->assertStringContainsString('Published 1', $result);
    }

    public function testFutureEntryStaysQueuedAndUnpublished(): void
    {
        $page = $this->createDraft('future-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '13:00:00')]);

        $this->service()->run(self::$now);

        $this->assertFalse($this->refreshed($page)->isListed());
        $this->assertCount(1, $this->queueRows());
    }

    public function testEntryWithPageButNoDateStaysQueued(): void
    {
        // Regression: these half-filled rows used to be silently deleted.
        $page = $this->createDraft('no-date-yet');
        $this->setQueue([$this->entry($page, '', '')]);

        $this->service()->run(self::$now);

        $this->assertCount(1, $this->queueRows());
        $this->assertFalse($this->refreshed($page)->isListed());
    }

    public function testEntryWithDateButNoPageStaysQueued(): void
    {
        $this->setQueue([['page' => [], 'scheduledPublishDate' => '2026-09-01', 'scheduledPublishTime' => '09:00:00']]);

        $this->service()->run(self::$now);

        $this->assertCount(1, $this->queueRows());
    }

    public function testDueEntryWithEmptyTimeIsDueAtMidnight(): void
    {
        $page = $this->createDraft('midnight-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '')]);

        $this->service()->run(self::$now);

        $this->assertTrue($this->refreshed($page)->isListed());
        $this->assertCount(0, $this->queueRows());
    }

    public function testAlreadyListedPageLeavesQueueWithoutBeingCounted(): void
    {
        $page = $this->createDraft('already-listed');
        self::$kirby->impersonate('kirby', fn (): Page => $page->changeStatus('listed'));
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);

        $result = $this->service()->run(self::$now);

        $this->assertCount(0, $this->queueRows());
        $this->assertStringContainsString('Published 0', $result);
    }

    public function testNothingDueDoesNotRewriteTheSiteField(): void
    {
        $page = $this->createDraft('quiet-run');
        $this->setQueue([$this->entry($page, '2026-12-25', '09:00:00')]);
        $before = $this->resetSiteFileMtime();

        $this->service()->run(self::$now);

        $this->assertSame($before, $this->siteFileMtime(), 'site.txt must not be rewritten when nothing changed');
    }

    public function testMalformedEntryIsKeptAndLaterEntriesStillProcess(): void
    {
        // A hand-mangled date must not abort the run (the old code returned
        // mid-loop on the first error, stranding everything after it).
        $broken = $this->createDraft('broken-date');
        $due = $this->createDraft('still-processed');
        $this->setQueue([
            $this->entry($broken, 'not-a-date', 'not-a-time'),
            $this->entry($due, '2026-09-03', '11:00:00'),
        ]);

        $this->service()->run(self::$now);

        $this->assertTrue($this->refreshed($due)->isListed());
        $rows = $this->queueRows();
        $this->assertCount(1, $rows);
        $this->assertFalse($this->refreshed($broken)->isListed());
    }

    public function testPublishingClearsThePagesOwnScheduleFields(): void
    {
        $page = $this->createDraft('self-scheduled', [
            'scheduledPublishDate' => '2026-09-03',
            'scheduledPublishTime' => '11:00:00',
        ]);
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);

        $this->service()->run(self::$now);

        $refreshed = $this->refreshed($page);
        $this->assertTrue($refreshed->isListed());
        $this->assertTrue($refreshed->content()->get('scheduledPublishDate')->isEmpty());
        $this->assertTrue($refreshed->content()->get('scheduledPublishTime')->isEmpty());
    }

    public function testQueueAddsAnEntryForThePage(): void
    {
        $page = $this->createDraft('queued-page');

        $this->service()->queue($page, '2026-10-01', '08:30:00');

        $rows = $this->queueRows();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-10-01', $this->rowValue($rows[0], 'scheduledPublishDate'));
        $this->assertSame('08:30:00', $this->rowValue($rows[0], 'scheduledPublishTime'));
    }

    public function testQueueTwiceUpsertsToASingleEntryWithTheNewerValues(): void
    {
        $page = $this->createDraft('upserted-page');

        $this->service()->queue($page, '2026-10-01', '08:30:00');
        $this->service()->queue($page, '2026-11-05', '17:00:00');

        $rows = $this->queueRows();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-11-05', $this->rowValue($rows[0], 'scheduledPublishDate'));
        $this->assertSame('17:00:00', $this->rowValue($rows[0], 'scheduledPublishTime'));
    }

    public function testQueueDefaultsAnEmptyTimeToMidnight(): void
    {
        $page = $this->createDraft('date-only-page');

        $this->service()->queue($page, '2026-10-01', '');

        $this->assertSame('00:00:00', $this->rowValue($this->queueRows()[0], 'scheduledPublishTime'));
    }

    public function testQueueWithUnchangedValuesDoesNotRewriteTheSiteField(): void
    {
        $page = $this->createDraft('unchanged-page');
        $this->service()->queue($page, '2026-10-01', '08:30:00');
        $before = $this->resetSiteFileMtime();

        $this->service()->queue($page, '2026-10-01', '08:30:00');

        $this->assertSame($before, $this->siteFileMtime(), 'an unchanged upsert must not rewrite site.txt');
    }

    public function testRemoveDeletesThePagesEntry(): void
    {
        $page = $this->createDraft('removed-page');
        $other = $this->createDraft('other-page');
        $this->service()->queue($page, '2026-10-01', '08:30:00');
        $this->service()->queue($other, '2026-10-02', '09:00:00');

        $this->service()->remove($page);

        $rows = $this->queueRows();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-10-02', $this->rowValue($rows[0], 'scheduledPublishDate'));
    }

    public function testRemoveLeavesMultiPageEntriesAlone(): void
    {
        // Multi-page rows are hand-made in the site tab; per-page bookkeeping
        // must not dismantle them.
        $a = $this->createDraft('multi-a');
        $b = $this->createDraft('multi-b');
        $this->setQueue([[
            'page' => [$a->uuid()?->toString() ?? $a->id(), $b->uuid()?->toString() ?? $b->id()],
            'scheduledPublishDate' => '2026-10-01',
            'scheduledPublishTime' => '08:30:00',
        ]]);

        $this->service()->remove($a);

        $this->assertCount(1, $this->queueRows());
    }

    public function testAuthoriseIsOpenWhenNoTokenConfigured(): void
    {
        $this->assertTrue($this->service()->authorise(null));
        $this->assertTrue($this->service()->authorise('anything'));
    }

    // --- scheduledBy capture -------------------------------------------------

    public function testQueueCapturesTheCurrentUserAsScheduler(): void
    {
        $page = $this->createDraft('scheduled-by-a');

        self::$kirby->impersonate('editor-a', fn () => $this->service()->queue($page, '2026-10-01', '08:30:00'));

        $this->assertSame('editor-a', $this->rowValue($this->queueRows()[0], 'scheduledBy'));
    }

    public function testReschedulingByADifferentUserUpdatesTheScheduler(): void
    {
        $page = $this->createDraft('scheduled-by-b');
        self::$kirby->impersonate('editor-a', fn () => $this->service()->queue($page, '2026-10-01', '08:30:00'));

        self::$kirby->impersonate('editor-b', fn () => $this->service()->queue($page, '2026-11-05', '17:00:00'));

        $this->assertSame('editor-b', $this->rowValue($this->queueRows()[0], 'scheduledBy'));
    }

    public function testAnUnchangedResaveLeavesTheOriginalSchedulerAlone(): void
    {
        $page = $this->createDraft('scheduled-by-unchanged');
        self::$kirby->impersonate('editor-a', fn () => $this->service()->queue($page, '2026-10-01', '08:30:00'));

        // Same date/time, different "current user" — a routine re-save by
        // someone else must not silently reassign authorship.
        self::$kirby->impersonate('editor-b', fn () => $this->service()->queue($page, '2026-10-01', '08:30:00'));

        $this->assertSame('editor-a', $this->rowValue($this->queueRows()[0], 'scheduledBy'));
    }

    public function testDueEntryPublishesWhenSchedulerIsStoredAsAUserReferenceList(): void
    {
        // Regression: once a row's scheduledBy is touched through the
        // Panel's `users` field widget, Kirby re-serialises it as a YAML
        // list of `user://` references rather than the bare id this
        // service writes — reading that as a plain string used to throw
        // ("Array to string conversion"), silently stranding the whole
        // entry (never published) rather than just losing the scheduler.
        $page = $this->createDraft('scheduler-as-reference-list');
        self::$kirby->impersonate('kirby', fn () => self::$kirby->site()->update([
            'scheduled' => Yaml::encode([[
                'page' => [$page->uuid()->toString()],
                'scheduledPublishDate' => '2026-09-03',
                'scheduledPublishTime' => '11:00:00',
                'scheduledBy' => [self::$kirby->users()->findByKey('editor-a')->uuid()->toString()],
            ]]),
        ]));

        $emailService = $this->createMock(EmailSender::class);
        $emailService->expects($this->once())->method('send')->willReturn(true);

        $result = $this->service($emailService)->run(self::$now);

        $this->assertTrue($this->refreshed($page)->isListed());
        $this->assertStringContainsString('Published 1', $result);
        $this->assertSame('editor-a', $this->rowValue($this->historyRows()[0], 'scheduledBy'));
    }

    public function testManuallyAddedEntryWithNoSchedulerStillPublishes(): void
    {
        $page = $this->createDraft('no-scheduler-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);

        $emailService = $this->createStub(EmailSender::class);
        $emailService->method('send')->willReturn(true);

        $result = $this->service($emailService)->run(self::$now);

        $this->assertTrue($this->refreshed($page)->isListed());
        $this->assertStringContainsString('Published 1', $result);
        $this->assertSame('', $this->rowValue($this->historyRows()[0], 'scheduledBy'));
    }

    // --- history ---------------------------------------------------------

    public function testPublishingAppendsAHistoryRowWithSchedulerTitleAndPublishedAt(): void
    {
        $page = $this->createDraft('history-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00', 'editor-a')]);

        $emailService = $this->createStub(EmailSender::class);
        $emailService->method('send')->willReturn(true);
        $this->service($emailService)->run(self::$now);

        $rows = $this->historyRows();
        $this->assertCount(1, $rows);
        $this->assertSame('editor-a', $this->rowValue($rows[0], 'scheduledBy'));
        $this->assertSame('2026-09-03 12:00:00', $this->rowValue($rows[0], 'publishedAt'));
        $this->assertSame('history-page', $this->rowValue($rows[0], 'title'));
    }

    public function testUnresolvedEntriesAddNoHistoryRow(): void
    {
        $page = $this->createDraft('future-history-page');
        $this->setQueue([$this->entry($page, '2026-12-25', '09:00:00')]);

        $this->service()->run(self::$now);

        $this->assertCount(0, $this->historyRows());
    }

    public function testHistoryOlderThan30DaysIsPrunedOnEveryRun(): void
    {
        // self::$now is 2026-09-03; 30 days back is 2026-08-04.
        $this->setHistory([
            $this->historyRow('page://old', 'Old page', 'editor-a', '2026-07-20 10:00:00'),
            $this->historyRow('page://recent', 'Recent page', 'editor-a', '2026-08-20 10:00:00'),
        ]);

        $this->service()->run(self::$now);

        $rows = $this->historyRows();
        $this->assertCount(1, $rows);
        $this->assertSame('Recent page', $this->rowValue($rows[0], 'title'));
    }

    public function testHistoryPruneAloneStillRewritesWhenTheQueueDidNotChange(): void
    {
        $this->setHistory([$this->historyRow('page://old', 'Old page', 'editor-a', '2026-07-20 10:00:00')]);

        $this->service()->run(self::$now);

        $this->assertCount(0, $this->historyRows());
    }

    public function testNothingDueAndNoStaleHistoryDoesNotRewriteTheSiteField(): void
    {
        $this->setHistory([$this->historyRow('page://recent', 'Recent page', 'editor-a', '2026-08-20 10:00:00')]);
        $before = $this->resetSiteFileMtime();

        $this->service()->run(self::$now);

        $this->assertSame($before, $this->siteFileMtime(), 'site.txt must not be rewritten when nothing changed');
    }

    // --- confirmation email ------------------------------------------------

    public function testPublishingSendsOneConfirmationEmailToTheScheduler(): void
    {
        $page = $this->createDraft('email-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00', 'editor-a')]);

        $emailService = $this->createMock(EmailSender::class);
        $emailService->expects($this->once())
            ->method('send')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                'editor-a@example.org',
                $this->anything(),
                $this->anything(),
            )
            ->willReturn(true);

        $this->service($emailService)->run(self::$now);
    }

    public function testFailedSendIsLogged(): void
    {
        $page = $this->createDraft('email-failed-send-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00', 'editor-a')]);

        $emailService = $this->createStub(EmailSender::class);
        $emailService->method('send')->willReturn(false);

        $this->service($emailService)->run(self::$now);

        $logFile = self::$kirby->root('logs') . '/scheduledPublish.log';
        $this->assertFileExists($logFile);
        $this->assertStringContainsString('Confirmation email not sent', file_get_contents($logFile));
    }

    public function testNoEmailSentWhenTheEntryHasNoKnownScheduler(): void
    {
        $page = $this->createDraft('email-no-scheduler-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);

        $emailService = $this->createMock(EmailSender::class);
        $emailService->expects($this->never())->method('send');

        $this->service($emailService)->run(self::$now);
    }

    public function testNoEmailSentAndNoThrowWhenTheSchedulerNoLongerExists(): void
    {
        $page = $this->createDraft('email-deleted-scheduler-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00', 'no-longer-a-user')]);

        $emailService = $this->createMock(EmailSender::class);
        $emailService->expects($this->never())->method('send');

        $result = $this->service($emailService)->run(self::$now);

        $this->assertStringContainsString('Published 1', $result);
    }

    // ── bsbi-web#855: many pages due at once ──────────────────────────────

    public function testThirteenDuePagesAllPublishInOneRunWithinBudget(): void
    {
        $rows = [];
        $pages = [];
        for ($i = 1; $i <= 13; $i++) {
            $pages[] = $page = $this->createDraft('many-' . $i);
            $rows[] = $this->entry($page, '2026-09-03', '11:00:00');
        }
        $this->setQueue($rows);

        $result = $this->service()->run(self::$now);

        foreach ($pages as $page) {
            $this->assertTrue($this->refreshed($page)->isListed(), $page->slug() . ' published');
        }
        $this->assertCount(0, $this->queueRows());
        $this->assertCount(13, $this->historyRows());
        $this->assertStringContainsString('Published 13', $result);
    }

    public function testTheTimeBudgetStopsTheRunAndTheNextRunCarriesOn(): void
    {
        $pages = [];
        $rows = [];
        for ($i = 1; $i <= 5; $i++) {
            $pages[] = $page = $this->createDraft('budget-' . $i);
            $rows[] = $this->entry($page, '2026-09-03', '11:00:00');
        }
        $this->setQueue($rows);

        // Each look at the clock is 8 seconds later; the budget is 20 seconds.
        $result = $this->service(null, $this->steppingClock(8.0), 20)->run(self::$now);

        $published = array_filter($pages, fn (Page $page): bool => $this->refreshed($page)->isListed());
        $this->assertNotEmpty($published, 'some pages publish before the budget runs out');
        $this->assertLessThan(5, count($published), 'the run stops when the budget runs out');
        // Progress is saved as it goes: what published is in the history and off the queue.
        $this->assertCount(count($published), $this->historyRows());
        $this->assertCount(5 - count($published), $this->queueRows());
        $this->assertStringContainsString('still due', $result);

        // The next run carries on with the rest.
        $this->service()->run(self::$now);
        foreach ($pages as $page) {
            $this->assertTrue($this->refreshed($page)->isListed(), $page->slug() . ' published by the next run');
        }
        $this->assertCount(0, $this->queueRows());
        $this->assertCount(5, $this->historyRows());
    }

    public function testConfirmationEmailsGoOutAfterThePublishing(): void
    {
        $pages = [];
        $rows = [];
        for ($i = 1; $i <= 3; $i++) {
            $pages[] = $page = $this->createDraft('email-after-' . $i);
            $rows[] = $this->entry($page, '2026-09-03', '11:00:00', 'editor-a');
        }
        $this->setQueue($rows);

        $listedWhenSent = [];
        $emailService = $this->createStub(EmailSender::class);
        $emailService->method('send')->willReturnCallback(function () use (&$listedWhenSent, $pages): bool {
            $listedWhenSent[] = count(array_filter($pages, fn (Page $page): bool => $this->refreshed($page)->isListed()));
            return true;
        });

        $this->service($emailService)->run(self::$now);

        // A slow mail server can't hold up publishing: every page is out before the first email.
        $this->assertSame([3, 3, 3], $listedWhenSent);
    }

    public function testASecondRunWhileOneIsGoingDoesNothing(): void
    {
        $page = $this->createDraft('locked-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);

        $logs = self::$kirby->root('logs');
        if (!is_dir($logs)) {
            mkdir($logs, 0777, true);
        }
        $handle = fopen($logs . '/scheduledPublish.lock', 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        try {
            $result = $this->service()->run(self::$now);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertStringContainsString('already running', $result);
        $this->assertFalse($this->refreshed($page)->isListed());
        $this->assertCount(1, $this->queueRows());

        // Once the other run has finished, the next one goes ahead.
        $this->service()->run(self::$now);
        $this->assertTrue($this->refreshed($page)->isListed());
    }

    public function testALockThatCannotBeOpenedDoesNotStopPublishing(): void
    {
        // A lock file that can't be opened (permissions, a folder in its
        // place) must not read as "already running": that would quietly stop
        // scheduled publishing for good. It runs, unlocked, and says so.
        $page = $this->createDraft('no-lock-page');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);
        $lockPath = self::$kirby->root('logs') . '/scheduledPublish.lock';
        if (!is_dir(dirname($lockPath))) {
            mkdir(dirname($lockPath), 0777, true);
        }
        @unlink($lockPath);
        mkdir($lockPath);
        try {
            $result = $this->service()->run(self::$now);
        } finally {
            rmdir($lockPath);
        }

        $this->assertStringContainsString('Published 1', $result);
        $this->assertTrue($this->refreshed($page)->isListed());
        $log = (string)file_get_contents(self::$kirby->root('logs') . '/scheduledPublish.log');
        $this->assertStringContainsString('Could not open the run lock', $log);
    }

    public function testTheFirstDueEntryAlwaysPublishesEvenIfTheClockSaysOutOfTime(): void
    {
        $first = $this->createDraft('progress-first');
        $second = $this->createDraft('progress-second');
        $this->setQueue([
            $this->entry($first, '2026-09-03', '11:00:00'),
            $this->entry($second, '2026-09-03', '11:00:00'),
        ]);

        // Every look at the clock is a minute later than the last; budget 1s.
        $this->service(null, $this->steppingClock(60.0), 1)->run(self::$now);

        $this->assertTrue($this->refreshed($first)->isListed(), 'every run makes progress');
        $this->assertFalse($this->refreshed($second)->isListed(), 'and then stops');
        $this->assertCount(1, $this->queueRows());
    }

    public function testAMultiPageEntryCutOffPartWayCarriesOnWithoutDuplicates(): void
    {
        $pages = [];
        for ($i = 1; $i <= 3; $i++) {
            $pages[] = $this->createDraft('multi-' . $i);
        }
        $this->setQueue([[
            'page' => array_map(fn (Page $page): string => $page->uuid()?->toString() ?? $page->id(), $pages),
            'scheduledPublishDate' => '2026-09-03',
            'scheduledPublishTime' => '11:00:00',
            'scheduledBy' => '',
        ]]);

        // 12s per clock read, budget 20s: the second page fits, the third doesn't.
        $result = $this->service(null, $this->steppingClock(12.0), 20)->run(self::$now);

        $done = array_filter($pages, fn (Page $page): bool => $this->refreshed($page)->isListed());
        $this->assertGreaterThan(0, count($done));
        $this->assertLessThan(3, count($done));
        $this->assertCount(1, $this->queueRows(), 'the entry stays until all its pages are out');
        $this->assertCount(count($done), $this->historyRows());
        $this->assertStringContainsString('still due', $result);

        $this->service()->run(self::$now);

        foreach ($pages as $page) {
            $this->assertTrue($this->refreshed($page)->isListed());
        }
        $this->assertCount(0, $this->queueRows());
        $this->assertCount(3, $this->historyRows(), 'one history row per page, no duplicates');
    }

    public function testAFailingEmailDoesNotStopTheOthersOrTheReport(): void
    {
        $pages = [];
        $rows = [];
        for ($i = 1; $i <= 3; $i++) {
            $pages[] = $page = $this->createDraft('email-fail-' . $i);
            $rows[] = $this->entry($page, '2026-09-03', '11:00:00', 'editor-a');
        }
        $this->setQueue($rows);

        $calls = 0;
        $emailService = $this->createStub(EmailSender::class);
        $emailService->method('send')->willReturnCallback(function () use (&$calls): bool {
            $calls++;
            if ($calls === 1) {
                throw new \RuntimeException('mail server down');
            }
            return true;
        });

        $result = $this->service($emailService)->run(self::$now);

        $this->assertSame(3, $calls, 'every email is tried');
        $this->assertStringContainsString('Published 3', $result);
    }

    public function testATitleWithALineBreakCannotForgeALogLine(): void
    {
        $page = self::$kirby->impersonate('kirby', fn (): Page => $this->createDraft('log-forge')
            ->update(['title' => "Real title\n26:01:01 00:00:00 Forged line"]));
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);

        $this->service()->run(self::$now);

        $log = (string)file_get_contents(self::$kirby->root('logs') . '/scheduledPublish.log');
        $this->assertStringNotContainsString("\n26:01:01 00:00:00 Forged line", $log);
        $this->assertStringContainsString('Real title 26:01:01 00:00:00 Forged line', $log);
    }

    public function testADueEntryPointingAtNoPageIsLogged(): void
    {
        $this->setQueue([[
            'page' => ['page://no-such-page'],
            'scheduledPublishDate' => '2026-09-03',
            'scheduledPublishTime' => '11:00:00',
            'scheduledBy' => '',
        ]]);

        $this->service()->run(self::$now);

        $this->assertCount(1, $this->queueRows(), 'kept, for an editor to fix');
        $log = (string)file_get_contents(self::$kirby->root('logs') . '/scheduledPublish.log');
        $this->assertStringContainsString('points at no page', $log);
    }

    // ── bsbi-web#855 (again): a page that can't be published ─────────────

    public function testAPageThatCannotBePublishedDoesNotStopTheRestOfItsEntry(): void
    {
        // Thirteen stories picked in one site-tab row, the fifth missing a
        // required field: Kirby refuses to list it. The other twelve still go.
        $pages = [];
        for ($i = 1; $i <= 13; $i++) {
            $pages[] = $i === 5
                ? $this->createDraft('row-story-' . $i, [], 'strict')
                : $this->createDraft('row-story-' . $i);
        }
        $row = $this->entry($pages[0], '2026-09-03', '11:00:00');
        $row['page'] = array_map(fn (Page $page): string => $page->uuid()->toString(), $pages);
        $this->setQueue([$row]);

        $result = $this->service()->run(self::$now);

        foreach ($pages as $i => $page) {
            $this->assertSame($i !== 4, $this->refreshed($page)->isListed(), 'story ' . ($i + 1));
        }
        $this->assertStringContainsString('Published 12', $result);
        $this->assertStringNotContainsString('out of time', $result);
        $this->assertCount(1, $this->queueRows(), 'kept, so it publishes once fixed');
        $log = (string)file_get_contents(self::$kirby->root('logs') . '/scheduledPublish.log');
        $this->assertStringContainsString('Could not publish row-story-5', $log);
        $this->assertStringContainsString('Summary', $log);
    }

    public function testAPageThatCannotBePublishedDoesNotStopTheOtherEntries(): void
    {
        $rows = [];
        $pages = [];
        for ($i = 1; $i <= 13; $i++) {
            $pages[] = $page = $i === 1
                ? $this->createDraft('single-story-' . $i, [], 'strict')
                : $this->createDraft('single-story-' . $i);
            $rows[] = $this->entry($page, '2026-09-03', '11:00:00');
        }
        $this->setQueue($rows);

        $result = $this->service()->run(self::$now);

        $this->assertFalse($this->refreshed($pages[0])->isListed());
        for ($i = 1; $i < 13; $i++) {
            $this->assertTrue($this->refreshed($pages[$i])->isListed(), 'story ' . ($i + 1));
        }
        $this->assertStringContainsString('Published 12', $result);
        $this->assertCount(1, $this->queueRows());
    }

    public function testThePageThatCannotBePublishedShowsWhyOnItsQueueRow(): void
    {
        $page = $this->createDraft('why-story', [], 'strict');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00', 'editor-a')]);

        $this->service($this->createStub(EmailSender::class))->run(self::$now);

        $rows = $this->queueRows();
        $this->assertCount(1, $rows);
        $problem = $this->rowValue($rows[0], 'publishProblem');
        $this->assertStringContainsString('why-story', $problem);
        $this->assertStringContainsString('Summary', $problem);
    }

    public function testTheSchedulerIsEmailedOnceWhenTheirPageCannotBePublished(): void
    {
        $page = $this->createDraft('tell-story', [], 'strict');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00', 'editor-a')]);

        $sent = [];
        $emailService = $this->createStub(EmailSender::class);
        $emailService->method('send')->willReturnCallback(
            function (string $template, string $from, string $replyTo, string $to, string $subject, array $data) use (&$sent): bool {
                $sent[] = [$template, $to, $data];
                return true;
            }
        );

        // Every five minutes the run tries again; the editor hears once.
        $this->service($emailService)->run(self::$now);
        $this->service($emailService)->run(self::$now->modify('+5 minutes'));
        $this->service($emailService)->run(self::$now->modify('+10 minutes'));

        $this->assertCount(1, $sent);
        [$template, $to, $data] = $sent[0];
        $this->assertSame('scheduled-publish-failed', $template);
        $this->assertSame('editor-a@example.org', $to);
        $this->assertIsArray($data['pages']);
        $this->assertSame('tell-story', $data['pages'][0]['title']);
        $this->assertStringContainsString('Summary', $data['pages'][0]['problem']);
    }

    public function testOnceFixedTheStuckPageGoesOnTheNextRun(): void
    {
        $page = $this->createDraft('fixed-story', [], 'strict');
        $this->setQueue([$this->entry($page, '2026-09-03', '11:00:00')]);
        $this->service()->run(self::$now);
        $this->assertFalse($this->refreshed($page)->isListed());

        self::$kirby->impersonate('kirby', fn () => $this->refreshed($page)->update(['summary' => 'Now filled in']));
        $this->service()->run(self::$now->modify('+5 minutes'));

        $this->assertTrue($this->refreshed($page)->isListed());
        $this->assertCount(0, $this->queueRows());
    }

    public function testAStuckPageDoesNotUseUpARunsGuaranteedProgress(): void
    {
        // Every run publishes at least one page whatever the clock says. A
        // page that fails first must not count as that one, or a stuck page
        // at the front of the queue would stop everything behind it.
        $stuck = $this->createDraft('progress-stuck', [], 'strict');
        $good = $this->createDraft('progress-good');
        $this->setQueue([
            $this->entry($stuck, '2026-09-03', '11:00:00'),
            $this->entry($good, '2026-09-03', '11:00:00'),
        ]);

        $this->service(null, $this->steppingClock(60.0), 1)->run(self::$now);

        $this->assertTrue($this->refreshed($good)->isListed());
    }

    public function testAStuckPageInARowDoesNotUseUpARunsGuaranteedProgress(): void
    {
        $stuck = $this->createDraft('row-progress-stuck', [], 'strict');
        $good = $this->createDraft('row-progress-good');
        $row = $this->entry($stuck, '2026-09-03', '11:00:00');
        $row['page'] = [$stuck->uuid()->toString(), $good->uuid()->toString()];
        $this->setQueue([$row]);

        $this->service(null, $this->steppingClock(60.0), 1)->run(self::$now);

        $this->assertTrue($this->refreshed($good)->isListed());
    }

    public function testTheRunLockIsLetGoBeforeTheConfirmationEmails(): void
    {
        // A slow or stuck mail server must not hold the lock, or every
        // following run reports "already running" and publishes nothing.
        $first = $this->createDraft('lock-email-first');
        $later = $this->createDraft('lock-email-later');
        $this->setQueue([
            $this->entry($first, '2026-09-03', '11:00:00', 'editor-a'),
            $this->entry($later, '2026-09-03', '11:30:00'),
        ]);

        $nested = '';
        $emailService = $this->createStub(EmailSender::class);
        $emailService->method('send')->willReturnCallback(function () use (&$nested): bool {
            // The next cron fires while this email is still sending.
            $nested = $this->service($this->createStub(EmailSender::class))->run(self::$now->modify('+35 minutes'));
            return true;
        });

        $this->service($emailService)->run(self::$now->modify('-25 minutes'));

        $this->assertStringNotContainsString('already running', $nested);
        $this->assertTrue($this->refreshed($later)->isListed());
    }

    public function testARunStopsBeforeItRunsOutOfMemoryAndTheNextCarriesOn(): void
    {
        $pages = [];
        $rows = [];
        for ($i = 1; $i <= 3; $i++) {
            $pages[] = $page = $this->createDraft('memory-story-' . $i);
            $rows[] = $this->entry($page, '2026-09-03', '11:00:00');
        }
        $this->setQueue($rows);

        // Memory is nearly used up from the start: one page per run.
        $nearlyFull = static fn (): float => 0.9;
        $result = (new ScheduledPublishService(self::$kirby, null, null, null, $nearlyFull))->run(self::$now);

        $this->assertStringContainsString('Published 1', $result);
        $this->assertStringContainsString('2 still due', $result);
        $this->assertCount(2, $this->queueRows());

        (new ScheduledPublishService(self::$kirby, null, null, null, $nearlyFull))->run(self::$now);
        (new ScheduledPublishService(self::$kirby, null, null, null, $nearlyFull))->run(self::$now);
        foreach ($pages as $page) {
            $this->assertTrue($this->refreshed($page)->isListed());
        }
    }

    public function testTheRouteResponseIsNeverCached(): void
    {
        // A cache in front of the site (Varnish, a CDN) answering the cron
        // from an earlier response would mean no run happens at all.
        $response = $this->service()->respond(null, self::$now);
        $this->assertSame(200, $response->code());
        $this->assertSame('no-store, max-age=0', $response->headers()['Cache-Control'] ?? null);

        self::$kirby->extend(['options' => ['scheduledPublish.token' => 'secret']]);
        try {
            $refused = (new ScheduledPublishService(self::$kirby))->respond('wrong', self::$now);
        } finally {
            self::$kirby->extend(['options' => ['scheduledPublish.token' => null]]);
        }
        $this->assertSame(403, $refused->code());
        $this->assertSame('no-store, max-age=0', $refused->headers()['Cache-Control'] ?? null);
    }

    /**
     * A clock that moves forward by $step seconds every time it is read.
     */
    private function steppingClock(float $step): \Closure
    {
        $time = 1000.0;
        return static function () use (&$time, $step): float {
            $time += $step;
            return $time;
        };
    }

    private function service(?EmailSender $emailService = null, ?\Closure $clock = null, ?int $budgetSeconds = null): ScheduledPublishService
    {
        return new ScheduledPublishService(self::$kirby, $emailService, $clock, $budgetSeconds);
    }

    /**
     * Creates a draft page under the site root.
     *
     * @param string $slug The page slug
     * @param array<string, string> $content Extra content fields
     * @param string $template The page template (`strict` has a required field)
     * @return Page The created draft
     */
    private function createDraft(string $slug, array $content = [], string $template = 'default'): Page
    {
        return self::$kirby->impersonate(
            'kirby',
            fn (): Page => self::$kirby->site()->createChild([
                'slug' => $slug,
                'template' => $template,
                'content' => ['title' => $slug] + $content,
            ])
        );
    }

    /**
     * Builds a queue row for a page.
     *
     * @param Page $page The page the row points at
     * @param string $date The scheduled date (Y-m-d, or '' / malformed for edge cases)
     * @param string $time The scheduled time (H:i:s, or '' / malformed for edge cases)
     * @param string $scheduledBy The scheduler's user id ('' when unknown)
     * @return array<string, mixed> The structure row
     */
    private function entry(Page $page, string $date, string $time, string $scheduledBy = ''): array
    {
        // UUID refs, as the Panel pages field stores them — plain ids do not
        // resolve drafts through toPages().
        return [
            'page' => [$page->uuid()?->toString() ?? $page->id()],
            'scheduledPublishDate' => $date,
            'scheduledPublishTime' => $time,
            'scheduledBy' => $scheduledBy,
        ];
    }

    /**
     * Builds a history row directly.
     *
     * @param string $pageRef The page UUID (does not need to resolve to a real page)
     * @param string $title The title snapshot
     * @param string $scheduledBy The scheduler's user id
     * @param string $publishedAt Y-m-d H:i:s
     * @return array<string, mixed> The structure row
     */
    private function historyRow(string $pageRef, string $title, string $scheduledBy, string $publishedAt): array
    {
        return [
            'page' => [$pageRef],
            'title' => $title,
            'scheduledBy' => $scheduledBy,
            'publishedAt' => $publishedAt,
        ];
    }

    /**
     * Writes the site's scheduled queue directly.
     *
     * @param array<int, array<string, mixed>> $rows Structure rows
     */
    private function setQueue(array $rows): void
    {
        self::$kirby->impersonate(
            'kirby',
            fn () => self::$kirby->site()->update(['scheduled' => Yaml::encode($rows)])
        );
    }

    /**
     * Writes the site's publish history directly.
     *
     * @param array<int, array<string, mixed>> $rows Structure rows
     */
    private function setHistory(array $rows): void
    {
        self::$kirby->impersonate(
            'kirby',
            fn () => self::$kirby->site()->update(['scheduledPublishHistory' => Yaml::encode($rows)])
        );
    }

    /**
     * Reads the current queue rows back from the site field.
     *
     * @return array<int, array<string, mixed>> The queue rows
     */
    private function queueRows(): array
    {
        return $this->siteStructureRows('scheduled');
    }

    /**
     * Reads the current history rows back from the site field.
     *
     * @return array<int, array<string, mixed>> The history rows
     */
    private function historyRows(): array
    {
        return $this->siteStructureRows('scheduledPublishHistory');
    }

    /**
     * @param string $field The site field name
     * @return array<int, array<string, mixed>> The decoded rows
     */
    private function siteStructureRows(string $field): array
    {
        $value = self::$kirby->site()->content()->get($field)->value();
        if ($value === null || trim((string)$value) === '') {
            return [];
        }
        $rows = Yaml::decode((string)$value);
        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Reads a row value tolerantly of key casing (Kirby lowercases content keys).
     *
     * @param array<string, mixed> $row The queue row
     * @param string $key The camelCase key
     * @return string The value as a string
     */
    private function rowValue(array $row, string $key): string
    {
        $normalised = array_change_key_case($row);
        return (string)($normalised[strtolower($key)] ?? '');
    }

    /**
     * Re-reads a page from the App, bypassing any stale object state.
     *
     * @param Page $page The page to refresh
     * @return Page The freshly resolved page
     */
    private function refreshed(Page $page): Page
    {
        $found = self::$kirby->site()->childrenAndDrafts()->find($page->slug());
        $this->assertInstanceOf(Page::class, $found);
        return $found;
    }

    /**
     * Stamps site.txt to a known baseline mtime and returns it, so a later
     * read-only {@see self::siteFileMtime()} call can prove whether a write
     * happened. Must be called exactly once, before the action under test.
     */
    private function resetSiteFileMtime(): int
    {
        $siteFile = self::$kirby->site()->root() . '/site.txt';
        touch($siteFile, self::$now->getTimestamp() - 3600);
        clearstatcache(true, $siteFile);
        return filemtime($siteFile);
    }

    /** Read-only: the current mtime of site.txt. */
    private function siteFileMtime(): int
    {
        $siteFile = self::$kirby->site()->root() . '/site.txt';
        clearstatcache(true, $siteFile);
        return filemtime($siteFile);
    }
}
