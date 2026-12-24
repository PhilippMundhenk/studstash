<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\SourceStats;

/** The tally of lookups per source and the warning when a source stopped working (#211). */
final class SourceStatsTest extends TestCase
{
    private const NOW = 1798000000; // 2026-12-22T...Z
    private const DAY = 86400;

    public function testRecordAndRead(): void
    {
        $stats = SourceStats::forDataDir($this->dir);
        $this->assertSame([], $stats->read());
        $this->assertTrue($stats->record('lego.com', 'lego/10001', 'ok', self::NOW));
        $this->assertTrue($stats->record("bad\tname", "lego/\n2", 'fail', self::NOW + 1));
        $this->file('source-lookups.tsv', (string) file_get_contents("{$this->dir}/source-lookups.tsv") . "garbage\nnot-a-date\tx\ty\tok\n2026-12-01T00:00:00Z\tx\ty\tmaybe\n");
        $this->assertSame([
            ['time' => self::NOW, 'source' => 'lego.com', 'set' => 'lego/10001', 'result' => 'ok'],
            ['time' => self::NOW + 1, 'source' => 'bad name', 'set' => 'lego/ 2', 'result' => 'fail'],
        ], $stats->read());
        $this->assertStringStartsWith(gmdate('Y-m-d\TH:i:s\Z', self::NOW) . "\tlego.com\tlego/10001\tok\n", (string) file_get_contents("{$this->dir}/source-lookups.tsv"));
    }

    public function testUnknownResultAndUnwritableFile(): void
    {
        $this->assertFalse((new SourceStats("{$this->dir}/missing/source-lookups.tsv"))->record('lego.com', 'lego/1', 'ok'));
        $this->expectException(\InvalidArgumentException::class);
        SourceStats::forDataDir($this->dir)->record('lego.com', 'lego/1', 'great');
    }

    public function testASourceIsFailingWhenEveryLookupOfSeveralSetsFailed(): void
    {
        $stats = SourceStats::forDataDir($this->dir);
        $stats->record('lego.com', 'lego/1', 'ok', self::NOW - 30 * self::DAY);
        $stats->record('archive.org', 'lego/1', 'ok', self::NOW - 30 * self::DAY);
        $stats->record('lego.com', 'lego/42652', 'none', self::NOW - 3 * self::DAY);
        $stats->record('lego.com', 'lego/42652', 'none', self::NOW - 2 * self::DAY);
        $this->assertSame([], $stats->failing(7, self::NOW), 'one set is not enough');
        $stats->record('lego.com', 'lego/71829', 'fail', self::NOW - self::DAY);
        $stats->record('archive.org', 'lego/71829', 'none', self::NOW - self::DAY);
        $stats->record('archive.org', 'lego/42652', 'ok', self::NOW - self::DAY);
        $this->assertSame(
            [['source' => 'lego.com', 'sets' => 2, 'days' => 7, 'last_ok' => gmdate('Y-m-d', self::NOW - 30 * self::DAY)]],
            $stats->failing(7, self::NOW),
            'archive.org found something in the window, lego.com did not',
        );
        $this->assertSame([], $stats->failing(0, self::NOW), '0 switches the warning off');
        $this->assertSame([], $stats->failing(1, self::NOW), 'only one set in the last day');
        $stats->record('cobi.eu', 'cobi/1', 'fail', self::NOW);
        $stats->record('cobi.eu', 'cobi/2', 'fail', self::NOW);
        $this->assertSame([null], array_column(array_filter($stats->failing(7, self::NOW), fn (array $w): bool => $w['source'] === 'cobi.eu'), 'last_ok'), 'never worked since the file was started');
        $stats->record('lego.com', 'lego/42652', 'ok', self::NOW);
        $this->assertSame(['cobi.eu'], array_column($stats->failing(7, self::NOW), 'source'), 'working again');
    }

    public function testOldLinesArePrunedWhenTheFileGrows(): void
    {
        $line = gmdate('Y-m-d\TH:i:s\Z', self::NOW - (SourceStats::KEEP_DAYS + 1) * self::DAY) . "\tlego.com\tlego/1\tnone\n";
        $this->file('source-lookups.tsv', str_repeat($line, (int) ceil(256 * 1024 / strlen($line)) + 1));
        $stats = SourceStats::forDataDir($this->dir);
        $this->assertTrue($stats->record('lego.com', 'lego/2', 'ok', self::NOW));
        $this->assertSame([['time' => self::NOW, 'source' => 'lego.com', 'set' => 'lego/2', 'result' => 'ok']], $stats->read());
    }
}
