<?php

declare(strict_types=1);

namespace Studstash;

/**
 * What the lookups of each source brought, as an append-only text file in the data folder,
 * <data>/source-lookups.tsv (#211): one line per lookup,
 *
 *     2026-12-24T10:00:00Z<TAB>lego.com<TAB>lego/42652<TAB>none
 *
 * with the result `ok` (instructions found), `none` (the source answered without instructions) or
 * `fail` (an error). The status page warns when every lookup of a source in the last days failed,
 * so a changed page does not go unnoticed for weeks. Lines older than KEEP_DAYS are dropped now
 * and then.
 */
final class SourceStats
{
    public const RESULTS = ['ok', 'none', 'fail'];

    /** How long lines are kept. */
    public const KEEP_DAYS = 90;

    /** The fewest different sets that must have failed before a source is called failing. */
    public const MIN_SETS = 2;

    /** Above this size the file is pruned to KEEP_DAYS. */
    private const PRUNE_BYTES = 256 * 1024;

    public function __construct(private readonly string $file)
    {
    }

    public static function forDataDir(string $dataDir): self
    {
        return new self($dataDir . '/source-lookups.tsv');
    }

    /** Adds one lookup; false when the file cannot be written (a missing data folder). */
    public function record(string $source, string $set, string $result, ?int $time = null): bool
    {
        if (!in_array($result, self::RESULTS, true)) {
            throw new \InvalidArgumentException("unknown result $result");
        }
        $clean = fn (string $s): string => str_replace(["\t", "\r", "\n"], ' ', $s);
        $time ??= time();
        $line = gmdate('Y-m-d\TH:i:s\Z', $time) . "\t" . $clean($source) . "\t" . $clean($set) . "\t$result\n";
        if (@file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) === false) {
            return false;
        }
        clearstatcache(true, $this->file);
        if ((int) @filesize($this->file) > self::PRUNE_BYTES) {
            $this->prune($time);
        }
        return true;
    }

    /** @return list<array{time: int, source: string, set: string, result: string}> oldest first; broken lines are skipped */
    public function read(): array
    {
        $lines = @file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $out = [];
        foreach ($lines === false ? [] : $lines as $line) {
            $cols = explode("\t", $line);
            $time = strtotime($cols[0]);
            if (count($cols) === 4 && $time !== false && in_array($cols[3], self::RESULTS, true)) {
                $out[] = ['time' => $time, 'source' => $cols[1], 'set' => $cols[2], 'result' => $cols[3]];
            }
        }
        return $out;
    }

    /**
     * The sources whose every lookup in the last $days days failed, for at least MIN_SETS different
     * sets; with the number of sets and the last time the source found instructions (null: never
     * since the file was started). $days 0 switches the warning off.
     *
     * @return list<array{source: string, sets: int, days: int, last_ok: ?string}>
     */
    public function failing(int $days, ?int $now = null): array
    {
        if ($days <= 0) {
            return [];
        }
        $since = ($now ?? time()) - $days * 86400;
        $sets = [];
        $working = [];
        $lastOk = [];
        foreach ($this->read() as $r) {
            if ($r['result'] === 'ok') {
                $lastOk[$r['source']] = gmdate('Y-m-d', $r['time']);
            }
            if ($r['time'] < $since) {
                continue;
            }
            if ($r['result'] === 'ok') {
                $working[$r['source']] = true;
            }
            $sets[$r['source']][$r['set']] = true;
        }
        $out = [];
        foreach ($sets as $source => $ids) {
            if (!isset($working[$source]) && count($ids) >= self::MIN_SETS) {
                $out[] = ['source' => (string) $source, 'sets' => count($ids), 'days' => $days, 'last_ok' => $lastOk[$source] ?? null];
            }
        }
        return $out;
    }

    /** Keeps only the lines of the last KEEP_DAYS days. */
    private function prune(int $now): void
    {
        $since = $now - self::KEEP_DAYS * 86400;
        $text = '';
        foreach ($this->read() as $r) {
            if ($r['time'] >= $since) {
                $text .= gmdate('Y-m-d\TH:i:s\Z', $r['time']) . "\t{$r['source']}\t{$r['set']}\t{$r['result']}\n";
            }
        }
        AtomicFile::write($this->file, $text);
    }
}
