<?php

declare(strict_types=1);

namespace Studstash;

/** Renders the status page (src/templates/health.php) in the shared layout (#36); advanced mode only. */
final class HealthPage
{
    /** Keys public/js/health.js uses; they go into the page's own JSON (#health-i18n). */
    public const JS_KEYS = [
        'health.repairing', 'health.repaired', 'health.repair_failed', 'health.backfill_started',
        'health.backfill_failed', 'health.backfill_running', 'status.network_error',
        'queue.empty', 'queue.summary', 'queue.state.queued', 'queue.state.running', 'queue.state.done', 'queue.state.failed',
        'queue.files', 'queue.phase.lookup', 'queue.phase.files', 'queue.phase.storing', 'queue.attempt', 'queue.next_try',
        'queue.retry', 'queue.remove', 'queue.set_page', 'queue.set_number', 'ignore.button', 'ignore.failed',
        'queue.reason.waiting', 'queue.reason.running', 'queue.reason.retry', 'queue.reason.done', 'queue.reason.no_instructions',
        'queue.reason.unknown', 'queue.reason.unreachable', 'queue.reason.partial', 'queue.reason.failed',
        'recheck.queued', 'recheck.failed',
    ];

    /**
     * The page opens at once with the last measurement of the slow part (#123); when that is old or
     * missing, $spawn starts a new one in the background and the script reloads the page when it is done.
     *
     * @param array<string, string> $cookie
     * @param ?\Closure(): bool $spawn starts bin/status-measure.php; null: Health::spawnMeasure()
     */
    public static function render(Health $health, I18n $i18n, array $cookie, string $assetVersion, Mode $mode, ?\Closure $spawn = null): string
    {
        $strings = [];
        foreach (self::JS_KEYS as $key) {
            $strings[$key] = $i18n->t($key);
        }
        // the report holds paths, sizes and log lines: it is only built for advanced mode
        $report = $mode->advanced($cookie) ? $health->report(false) : null;
        $measuring = false;
        if ($report !== null) {
            $measuring = $health->measuring() || ($health->stale() && ($spawn ?? fn (): bool => Health::spawnMeasure($report['data']['dir']))());
        }
        return Page::render('health', [
            'report' => $report,
            'measuring' => $measuring,
            'strings' => $strings,
            'assetVersion' => $assetVersion,
            'size' => BackupPage::size(...),
        ], $i18n, $cookie, $assetVersion, 'status', ['js/health.js'], $i18n->t('health.title'), $mode);
    }

    /**
     * The log page (#157): the end of the log file in the shared layout, newest at the bottom; the
     * plain text stays at api.php?action=log.
     *
     * @param array<string, string> $cookie
     */
    public static function renderLog(Log $log, I18n $i18n, array $cookie, string $assetVersion, Mode $mode): string
    {
        return Page::render('log', [
            'text' => $log->tail(),
            'assetVersion' => $assetVersion,
        ], $i18n, $cookie, $assetVersion, 'status', [], $i18n->t('logpage.title'), $mode);
    }
}
