<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Config;
use Studstash\Library;
use Studstash\Log;
use Studstash\Queue;
use Studstash\Recheck;
use Studstash\SourceCheckLog;
use Studstash\SourceStats;

/** Sets without instructions are asked for again with back-off, on a fake clock (#212). */
final class RecheckTest extends TestCase
{
    private Log $log;
    private Library $lib;
    private Queue $queue;
    private int $woken = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new Log("{$this->dir}/studstash.log");
        $this->lib = new Library($this->dir, '/downloads', $this->log);
        $this->queue = new Queue($this->dir, $this->log);
    }

    private function recheck(bool $enabled = true, ?Queue $queue = null, int $daily = 14, int $weekly = 90): Recheck
    {
        return new Recheck($this->lib, $this->log, $queue ?? $this->queue, function (): bool {
            $this->woken++;
            return true;
        }, $enabled, $daily, $weekly);
    }

    private static function at(string $day): int
    {
        return (int) strtotime("$day 12:00:00 UTC");
    }

    /** @return list<string> the sets waiting in the queue */
    private function queued(): array
    {
        $sets = array_column(array_filter($this->queue->all(), fn (array $j): bool => $j['origin'] === 'recheck' && $j['state'] === 'queued'), 'set');
        sort($sets);
        return $sets;
    }

    private function clearQueue(): void
    {
        foreach ($this->queue->all() as $job) {
            $this->queue->remove($job['id']);
        }
    }

    private function migrated(): void
    {
        $this->file('recheck.txt', Recheck::MIGRATED . ": 2026-12-01\n");
    }

    public function testBackOffDailyThenWeeklyThenMonthly(): void
    {
        $r = $this->recheck();
        $this->assertSame([1, 1, 7, 7, 30, 30], array_map($r->interval(...), [0, 13, 14, 89, 90, 400]));
        $this->assertSame('2026-12-02', $r->next('2026-12-01', '2026-12-01'));
        $this->assertSame('2026-12-15', $r->next('2026-12-01', '2026-12-14'));
        $this->assertSame('2026-12-22', $r->next('2026-12-01', '2026-12-15'), 'weekly from day 14');
        $this->assertSame('2027-03-31', $r->next('2026-12-01', '2027-03-01'), 'monthly from day 90');
        $this->assertSame('2026-12-02', $r->next('2026-12-05', '2026-12-01'), 'a since after the last check counts as day 0');
        $custom = $this->recheck(true, null, 3, 2);
        $this->assertSame([1, 30], [$custom->interval(2), $custom->interval(3)], 'weekly ends before daily: monthly at once');
        $cfg = Recheck::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_RECHECK_DAILY_FOR_DAYS' => '2', 'STUDSTASH_RECHECK_WEEKLY_FOR_DAYS' => '5', 'STUDSTASH_QUEUE_AUTOSTART' => '0']), $this->log);
        $this->assertSame([1, 7, 30], [$cfg->interval(1), $cfg->interval(2), $cfg->interval(5)]);
    }

    public function testDueSetsAreQueuedAtMostOnceADay(): void
    {
        $this->migrated();
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\ninstructions_missing: 2026-12-10\nadded: 2026-12-10\n");
        $this->file('sets/cobi/2149/set.txt', "name: Tank\ninstructions_missing: 2026-12-10\n");
        $this->file('sets/lego/10003/set.txt', "name: Marked\ninstructions_missing: 2026-12-10\n" . Library::IGNORED . ": 2026-12-10\n");
        $this->file('sets/lego/10001/set.txt', "name: Has PDFs\ninstruction: a.pdf\n");
        $this->file('sets/lego/10001/a.pdf', '%PDF');
        $this->file('sets/custom/mine/set.txt', "name: Mine\ninstructions_missing: 2026-12-10\n");
        $this->file('sets/lego/10004/set.txt', "name: No date\ninstructions_missing: yes\nadded: 2026-12-09\n");

        $r = $this->recheck()->run(self::at('2026-12-10'));
        $this->assertSame(['enabled' => true, 'sets' => 3, 'queued' => 1, 'migrated' => 0, 'recovered' => []], $r, 'only 10004 is due (missing since 12-09)');
        $this->assertSame(['lego/10004'], $this->queued());
        $this->assertSame(1, $this->woken);
        $rows = $this->recheck()->read();
        $this->assertSame(['cobi/2149', 'lego/10002', 'lego/10004'], array_keys($rows), 'marked, complete and brands without a source are not listed');
        $this->assertSame(['since' => '2026-12-10', 'last' => '2026-12-10', 'next' => '2026-12-11', 'checks' => 0], $rows['lego/10002']);
        $this->assertSame(['since' => '2026-12-09', 'last' => '2026-12-10', 'next' => '2026-12-11', 'checks' => 1], $rows['lego/10004']);

        $this->clearQueue();
        $this->assertSame(3, $this->recheck()->run(self::at('2026-12-11'))['queued']);
        $this->assertSame(['cobi/2149', 'lego/10002', 'lego/10004'], $this->queued());
        $this->clearQueue();
        $this->assertSame(0, $this->recheck()->run(self::at('2026-12-11') + 3600)['queued'], 'once a day');
        $this->assertSame(2, $this->woken, 'nothing queued, nobody woken');

        // twenty days later: weekly now
        $this->assertSame(3, $this->recheck()->run(self::at('2026-12-31'))['queued']);
        $this->assertSame('2027-01-07', $this->recheck()->read()['lego/10002']['next']);
        $this->clearQueue();
        $this->assertSame(0, $this->recheck()->run(self::at('2027-01-06'))['queued']);
        $this->assertSame(3, $this->recheck()->run(self::at('2027-01-07'))['queued']);

        // instructions arrived for one, another was marked by hand: both leave the list
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\ninstruction: b.pdf\n");
        $this->file('sets/lego/10002/b.pdf', '%PDF');
        $this->file('sets/cobi/2149/set.txt', "name: Tank\ninstructions_missing: 2026-12-10\n" . Library::IGNORED . ": 2027-01-08\n");
        $this->recheck()->run(self::at('2027-01-08'));
        $this->assertSame(['lego/10004'], array_keys($this->recheck()->read()));
        $this->assertStringContainsString('[lego/10004] recheck: asking the sources again (scheduled)', (string) file_get_contents($this->log->file));
    }

    public function testAtMostSoManyScheduledChecksPerRun(): void
    {
        $this->migrated();
        for ($n = 0; $n <= Recheck::MAX_PER_RUN; $n++) {
            $this->file('sets/lego/' . (20000 + $n) . '/set.txt', "instructions_missing: 2026-12-01\n");
        }
        $this->assertSame(Recheck::MAX_PER_RUN, $this->recheck()->run(self::at('2026-12-05'))['queued']);
        $this->assertSame(1, $this->recheck()->run(self::at('2026-12-05'))['queued'], 'the rest in the next run');
    }

    public function testTheMigrationChecksLegoSetsMarkedSinceThePageChangeOnce(): void
    {
        $this->file('sets/lego/42652/set.txt', "name: Tree House\ninstructions_missing: 2026-12-24\n");
        $this->file('sets/lego/71829/set.txt', "name: Dragon\ninstructions_missing: 2026-12-24\n");
        $this->file('sets/lego/6080/set.txt', "name: Old Castle\ninstructions_missing: 2026-11-20\n");
        $this->file('sets/cobi/2149/set.txt', "name: Tank\ninstructions_missing: 2026-12-20\n");
        $this->file('recheck.tsv', "id\tsince\tlast\tnext\tchecks\nlego/6080\t2026-11-20\t2026-12-20\t2026-12-27\t3\ncobi/2149\t2026-12-20\t2026-12-24\t2026-12-25\t1\nbroken line\n");
        $r = $this->recheck()->run(self::at('2026-12-24'));
        $this->assertSame([2, 2], [$r['migrated'], $r['queued']]);
        $this->assertSame(['lego/42652', 'lego/71829'], $this->queued());
        $this->assertSame(['since' => '2026-12-24', 'last' => '2026-12-24', 'next' => '2026-12-25', 'checks' => 1], $this->recheck()->read()['lego/42652']);
        $this->assertStringContainsString(Recheck::MIGRATED . ': 2026-12-24', (string) file_get_contents("{$this->dir}/recheck.txt"));
        $log = (string) file_get_contents($this->log->file);
        $this->assertStringContainsString('[recheck] migration: 2 LEGO sets without instructions since 2026-12-01 are checked again', $log);
        $this->assertStringContainsString('[lego/42652] recheck: asking the sources again (the lego.com page changed in December 2026)', $log);
        $this->clearQueue();
        $this->assertSame(0, $this->recheck()->run(self::at('2026-12-24') + 60)['migrated'], 'once');
        $this->assertSame([], $this->queued());
    }

    public function testASourceThatWorksAgainChecksEverySetItCanServe(): void
    {
        $this->migrated();
        $this->file('sets/lego/42652/set.txt', "instructions_missing: 2026-12-20\n");
        $this->file('sets/lego/71829/set.txt', "instructions_missing: 2026-12-20\n");
        $this->file('sets/cobi/2149/set.txt', "instructions_missing: 2026-12-20\n");
        $this->file('recheck.tsv', "id\tsince\tlast\tnext\tchecks\nlego/42652\t2026-12-20\t2026-12-24\t2026-12-25\t1\nlego/71829\t2026-12-20\t2026-12-24\t2026-12-25\t1\ncobi/2149\t2026-12-20\t2026-12-24\t2026-12-25\t1\n");
        $stats = SourceStats::forDataDir($this->dir);
        $stats->record('lego.com', 'lego/1', 'ok', self::at('2026-12-01'));
        $stats->record('lego.com', 'lego/42652', 'none', self::at('2026-12-20'));
        $this->assertSame([], $this->recheck()->run(self::at('2026-12-24'))['recovered'], 'nothing worked again yet');
        $stats->record('lego.com', 'lego/71829', 'fail', self::at('2026-12-21'));
        $stats->record('lego.com', 'lego/90001', 'ok', self::at('2026-12-24') + 60);
        $r = $this->recheck()->run(self::at('2026-12-24') + 120);
        $this->assertSame(['lego.com'], $r['recovered']);
        $this->assertSame(['lego/42652', 'lego/71829'], $this->queued(), 'also when checked today already; not the COBI set');
        $this->assertStringContainsString('[recheck] lego.com works again: 2 sets without instructions are checked again', (string) file_get_contents($this->log->file));
        $this->clearQueue();
        $this->assertSame([], $this->recheck()->run(self::at('2026-12-24') + 180)['recovered'], 'handled once');

        // a green source check counts as working again too
        $stats->record('cobi.eu', 'cobi/1', 'fail', self::at('2026-12-22'));
        $stats->record('cobi.eu', 'cobi/2149', 'fail', self::at('2026-12-23'));
        SourceCheckLog::forDataDir($this->dir)->write([
            ['source' => 'cobi.eu', 'set' => 'cobi/2149', 'label' => '', 'ok' => true, 'problems' => []],
            ['source' => 'archive.org', 'set' => '6080', 'label' => '', 'ok' => false, 'problems' => ['x']],
        ], self::at('2026-12-24') + 200);
        $this->assertSame(['cobi.eu'], $this->recheck()->run(self::at('2026-12-24') + 300)['recovered']);
        $this->assertSame(['cobi/2149'], $this->queued());
    }

    public function testCheckNow(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\ninstructions_missing: 2026-12-10\n");
        $this->file('sets/custom/mine/set.txt', "name: Mine\n");
        $r = $this->recheck();
        $this->assertSame(['ok' => true, 'error' => null], $r->checkNow('10002', self::at('2026-12-12')));
        $this->assertSame(['lego/10002'], $this->queued());
        $this->assertSame(['since' => '2026-12-12', 'last' => '2026-12-12', 'next' => '2026-12-13', 'checks' => 1], $r->read()['lego/10002']);
        $this->assertSame(1, $this->woken);
        $this->assertSame(2, $r->checkNow('lego/10002', self::at('2026-12-12'))['ok'] ? $r->read()['lego/10002']['checks'] : 0, 'asked for twice the same day: fine');
        $this->assertSame(['ok' => false, 'error' => 'Set not found: ../x'], $r->checkNow('../x'));
        $this->assertSame(['ok' => false, 'error' => 'Set not found: 10009'], $r->checkNow('10009'));
        $this->assertSame(['ok' => false, 'error' => 'This brand has no online source'], $r->checkNow('custom/mine'));
        $noQueue = new Recheck($this->lib, $this->log);
        $this->assertSame(['ok' => false, 'error' => 'Could not add the set to the download queue'], $noQueue->checkNow('10002'));
        $this->assertStringContainsString('[lego/10002] recheck: could not be queued: no queue', (string) file_get_contents($this->log->file));
    }

    public function testTheListForTheStatusPage(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\ninstructions_missing: 2026-12-10\n");
        $this->file('sets/lego/10004/set.txt', "instructions_missing: 2026-12-10\n");
        $this->file('sets/lego/10001/set.txt', "name: Arrived\ninstruction: a.pdf\n");
        $this->file('sets/lego/10003/set.txt', "name: Marked\ninstructions_missing: 2026-12-10\n" . Library::IGNORED . ": 2026-12-11\n");
        $this->file('recheck.tsv', "id\tsince\tlast\tnext\tchecks\n"
            . "lego/10002\t2026-12-10\t2026-12-12\t2026-12-19\t2\n"
            . "lego/10004\t2026-12-10\t2026-12-12\t2026-12-13\t1\n"
            . "lego/10001\t2026-12-10\t2026-12-12\t2026-12-13\t1\n"
            . "lego/10003\t2026-12-10\t2026-12-12\t2026-12-13\t1\n"
            . "lego/10009\t2026-12-10\t2026-12-12\t2026-12-13\t1\n"
            . "../x\t2026-12-10\t2026-12-12\t2026-12-13\t1\n"
            . "lego/10005\tnot-a-day\t2026-12-12\t2026-12-13\t1\n");
        $this->assertSame([
            ['id' => 'lego/10004', 'name' => '', 'since' => '2026-12-10', 'last' => '2026-12-12', 'next' => '2026-12-13', 'checks' => 1],
            ['id' => 'lego/10002', 'name' => 'Tiny Car', 'since' => '2026-12-10', 'last' => '2026-12-12', 'next' => '2026-12-19', 'checks' => 2],
        ], $this->recheck()->list(), 'soonest first; arrived, marked and removed sets are not shown');
    }

    public function testSwitchedOffOrWithoutDataFolder(): void
    {
        $this->file('sets/lego/10002/set.txt', "instructions_missing: 2026-12-01\n");
        $this->assertSame(['enabled' => false, 'sets' => 0, 'queued' => 0, 'migrated' => 0, 'recovered' => []], $this->recheck(false)->run());
        $this->assertFileDoesNotExist("{$this->dir}/recheck.tsv");
        $gone = new Recheck(new Library("{$this->dir}/missing", '/downloads', $this->log), $this->log);
        $this->assertSame(0, $gone->run()['sets']);
        $this->assertSame([], $gone->list());
        $off = Recheck::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_RECHECK_ENABLED' => 'false']), $this->log);
        $this->assertFalse($off->run()['enabled']);
    }
}
