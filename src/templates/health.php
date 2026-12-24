<?php
/**
 * The status page inside the layout (#36). Variables come from HealthPage::render(); every value
 * is escaped with $e or $t. Repairing and running the backfill change data: advanced mode only.
 *
 * @var ?array<string, mixed> $report Health::report(), null in simple mode; the slow figures are null until measured (#123)
 * @var bool $measuring a measurement runs in the background; the script reloads the page when it is done
 * @var array<string, string> $strings
 * @var string $assetVersion
 * @var \Studstash\I18n $i18n
 * @var \Closure(string): string $e
 * @var \Closure(string, array): string $t
 * @var \Closure(int): string $size
 */
?><link rel="stylesheet" href="css/health.css?v=<?= $e($assetVersion) ?>">
<main id="main" class="page page--text health-page">
    <h2 class="page-title"><?= $t('health.title') ?></h2>
    <p class="page-intro"><?= $t('health.intro') ?></p>
<?php if ($report === null): ?>
    <p class="empty" id="health-simple"><?= $t('health.simple_only') ?></p>
<?php else:
    $data = $report['data'];
    $backfill = $report['backfill'];
    $counts = $backfill['counts'];
    $cat = $report['catalog']['sets'];
    $check = $report['source_check'];
    // #132: one entry per set. A set in the queue list is said there; marked sets are listed apart.
    $inQueue = array_flip($report['queue']['sets']);
    $shown = $report['problems'] === null ? [] : array_values(array_filter($report['problems'], fn (array $p): bool => $p['kind'] !== 'ignored' && !isset($inQueue[$p['id']])));
    $ignored = $report['problems'] === null ? [] : array_values(array_filter($report['problems'], fn (array $p): bool => $p['kind'] === 'ignored'));
    $num = fn (string $id): string => explode('/', $id, 2)[1] ?? $id;
    $links = function (string $id) use ($e, $t): string {
        $parsed = \Studstash\SetId::parse($id);
        $out = '<a href="set.php?id=' . $e(rawurlencode($id)) . '">' . $t('queue.set_page') . '</a>';
        foreach ($parsed === null ? [] : \Studstash\Links::for($parsed) as $link) {
            if (in_array($link['label'], ['LEGO.com', 'Rebrickable'], true)) {
                $out .= ' &middot; <a href="' . $e($link['url']) . '" target="_blank" rel="noopener noreferrer">' . $e($link['label']) . '</a>';
            }
        }
        return $out;
    };
?>
<?php if (($report['cobi_manuals']['found'] ?? false) === true): /* #207: never switched on by itself */ ?>
    <p class="health-warning" id="health-cobi-manuals" role="status"><?= $t('health.cobi_manuals_back', [$report['cobi_manuals']['where'], \Studstash\Page::when((string) $report['cobi_manuals']['checked'])]) ?></p>
<?php endif; ?>
<?php foreach ($report['source_warnings'] as $warning): /* #211: a source that stopped working */ ?>
    <p class="health-warning" role="alert" data-source="<?= $e($warning['source']) ?>"><?= $t('health.source_failing', [$warning['source'], $warning['sets'], $warning['days']]) ?>
        <?= $warning['last_ok'] !== null ? $t('health.source_last_ok', [$warning['last_ok']]) : '' ?></p>
<?php endforeach; ?>
    <p id="health-measured" class="health-note" role="status" data-measuring="<?= $measuring ? '1' : '0' ?>" data-run="<?= $e((string) ($report['run'] ?? '')) ?>">
        <?= $report['measured'] !== null ? $t('statusmeasure.measured', [(string) $report['measured']]) : $t('statusmeasure.none') ?>
        <?= $measuring ? $t('statusmeasure.measuring') : '' ?>
    </p>

    <section class="health-section" aria-labelledby="health-overview">
        <h3 id="health-overview" class="section-title"><?= $t('health.title') ?></h3>
        <dl class="health-facts" id="health-facts">
            <dt><?= $t('health.version') ?></dt>
            <dd data-field="version"><?= $e($report['version']) ?></dd>
            <dt><?= $t('health.folder') ?></dt>
            <dd data-field="folder"><span class="health-path"><?= $e($data['dir']) ?></span>, <span class="<?= $data['status'] === 'ok' ? 'ok' : 'err' ?>"><?= $t('health.folder_' . $data['status']) ?></span></dd>
            <dt><?= $t('health.disk_label') ?></dt>
            <dd data-field="disk"><?= $data['sets'] !== null ? $t('health.sets_count', [$data['sets']]) . ', ' . $t('health.disk', [$size($data['bytes'])]) : $t('statusmeasure.pending') ?><?= $data['free'] !== null && $data['total'] !== null ? ', ' . $t('health.disk_free', [$size($data['free']), $size($data['total'])]) : '' ?></dd>
            <dt><?= $t('health.largest') ?></dt>
            <dd data-field="largest"><?php foreach ($data['largest'] as $i => $big): ?><?= $i > 0 ? ', ' : '' ?><a href="set.php?id=<?= $e(rawurlencode($big['id'])) ?>"><?= $e($num($big['id'])) ?></a> (<?= $e($size($big['bytes'])) ?>)<?php endforeach; ?></dd>
            <dt><?= $t('health.catalog_date') ?></dt>
            <dd data-field="catalog"><?= $report['catalog']['date'] !== null ? $e(\Studstash\Page::when($report['catalog']['date'])) : $t('health.catalog_none') ?></dd>
        </dl>
    </section>

    <section class="health-section" aria-labelledby="health-backfill">
        <h3 id="health-backfill" class="section-title"><?= $t('health.backfill_title') ?></h3>
        <p data-field="backfill"><strong><?= $t($backfill['running'] ? 'health.backfill_running' : 'health.backfill_idle') ?></strong>:
            <?= $t('health.backfill_counts', [$counts['done'], $counts['missing'], $counts['error']]) ?></p>
        <p data-field="catalog-counts"><?= $cat !== null ? $t('health.catalog_counts', [$cat['matched'], $cat['ambiguous'], $cat['unknown'], $cat['pending']]) : $t('statusmeasure.pending') ?></p>
        <p class="health-actions">
            <button id="health-backfill-run" class="btn btn-big" type="button"><?= $t('health.backfill_run') ?></button>
            <span id="health-backfill-status" class="health-note" role="status" aria-live="polite"></span>
        </p>
    </section>

    <section class="health-section" aria-labelledby="health-queue">
        <h3 id="health-queue" class="section-title"><?= $t('queue.title') ?></h3>
        <p class="health-note"><?= $t('queue.simple_hint') ?></p>
        <p id="queue-summary" role="status" aria-live="polite"></p>
        <ul class="health-problems" id="queue-list" data-list-reveal></ul>
        <p class="health-actions">
            <button id="queue-retry-all" class="btn" type="button"><?= $t('queue.retry_all') ?></button>
            <button id="queue-clear" class="btn" type="button"><?= $t('queue.clear') ?></button>
        </p>
    </section>

    <section class="health-section" aria-labelledby="health-sources">
        <h3 id="health-sources" class="section-title"><?= $t('health.source_title') ?></h3>
<?php if ($check === null): ?>
        <p id="health-source-never"><?= $t('health.source_never') ?></p>
<?php else: ?>
        <p><?= $t('health.source_checked', [$check['checked']]) ?></p>
        <ul class="health-checks" id="health-checks">
<?php foreach ($check['results'] as $r): ?>
            <li class="<?= $r['ok'] ? 'ok' : 'err' ?>"><strong><?= $e($r['source']) ?></strong> <?= $e($r['set']) ?>: <?= $t($r['ok'] ? 'health.source_ok' : 'health.source_fail') ?><?= $r['problems'] !== [] ? ' (' . $e(implode('; ', $r['problems'])) . ')' : '' ?></li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
    </section>

    <section class="health-section" aria-labelledby="health-recheck">
        <h3 id="health-recheck" class="section-title"><?= $t('recheck.title') ?></h3>
<?php if ($report['recheck'] === null): ?>
        <p id="health-recheck-off"><?= $t('recheck.off') ?></p>
<?php elseif ($report['recheck'] === []): ?>
        <p id="health-recheck-none"><?= $t('recheck.none') ?></p>
<?php else: ?>
        <p class="health-note"><?= $t('recheck.hint') ?></p>
        <ul class="health-problems" id="health-recheck-list" data-list-reveal>
<?php foreach ($report['recheck'] as $r): ?>
            <li class="health-problem" data-id="<?= $e($r['id']) ?>" data-next="<?= $e($r['next']) ?>">
                <span class="health-problem-text"><strong><?= $e($r['name'] !== '' ? $r['name'] . ' (' . $num($r['id']) . ')' : $t('queue.set_number', [$num($r['id'])])) ?></strong>:
                    <?= $t('recheck.dates', [$r['last'], $r['next']]) ?> <span class="health-links"><?= $links($r['id']) ?></span></span>
                <button class="btn health-recheck" type="button" data-id="<?= $e($r['id']) ?>"><?= $t('recheck.now') ?></button>
                <span class="health-result" role="status" aria-live="polite"></span>
            </li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
    </section>

    <section class="health-section" aria-labelledby="health-problems">
        <h3 id="health-problems" class="section-title"><?= $t('health.problems_title') ?></h3>
<?php if ($report['problems'] === null): ?>
        <p id="health-problems-pending"><?= $t('statusmeasure.pending') ?></p>
<?php elseif ($shown === []): ?>
        <p id="health-no-problems"><?= $t('health.problems_none') ?></p>
<?php else: ?>
        <ul class="health-problems" id="health-problems-list" data-list-reveal>
<?php foreach ($shown as $p): ?>
            <li class="health-problem" data-id="<?= $e($p['id']) ?>" data-kind="<?= $e($p['kind']) ?>">
                <span class="health-problem-text"><strong><?= $e(($p['name'] ?? '') !== '' ? $p['name'] . ' (' . $num($p['id']) . ')' : $t('queue.set_number', [$num($p['id'])])) ?></strong>:
                    <?= $t('health.kind_' . $p['kind']) ?><?= $p['detail'] !== '' ? ' (' . $e($p['detail']) . ')' : '' ?>
                    <span class="health-links"><?= $links($p['id']) ?></span></span>
<?php if ($p['repairable']): ?>
                <button class="btn health-repair" type="button" data-id="<?= $e($p['id']) ?>"><?= $t('health.repair') ?></button>
<?php endif; ?>
<?php if ($p['kind'] === 'no_instructions'): ?>
                <button class="btn health-ignore" type="button" data-id="<?= $e($p['id']) ?>" data-action="ignore"><?= $t('ignore.button') ?></button>
<?php endif; ?>
<?php if (!$p['repairable'] && $p['kind'] === 'variant'): ?>
                <span class="health-note"><?= $t('health.variant_hint') ?></span>
<?php elseif (!$p['repairable']): ?>
                <span class="health-note"><?= $t('health.no_repair') ?></span>
<?php endif; ?>
                <span class="health-result" role="status" aria-live="polite"></span>
            </li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
    </section>

<?php if ($ignored !== []): ?>
    <section class="health-section" aria-labelledby="health-ignored">
        <h3 id="health-ignored" class="section-title"><?= $t('ignore.title') ?></h3>
        <p class="health-note"><?= $t('ignore.hint') ?></p>
        <ul class="health-problems" id="health-ignored-list" data-list-reveal>
<?php foreach ($ignored as $p): ?>
            <li class="health-problem" data-id="<?= $e($p['id']) ?>" data-kind="ignored">
                <span class="health-problem-text"><strong><?= $e(($p['name'] ?? '') !== '' ? $p['name'] . ' (' . $num($p['id']) . ')' : $t('queue.set_number', [$num($p['id'])])) ?></strong>:
                    <?= $t('ignore.state') ?> <span class="health-links"><?= $links($p['id']) ?></span></span>
                <button class="btn health-ignore" type="button" data-id="<?= $e($p['id']) ?>" data-action="unignore"><?= $t('ignore.undo') ?></button>
                <span class="health-result" role="status" aria-live="polite"></span>
            </li>
<?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

    <section class="health-section" aria-labelledby="health-log">
        <h3 id="health-log" class="section-title"><?= $t('health.log_title') ?></h3>
<?php if ($report['log'] === []): ?>
        <p id="health-log-empty"><?= $t('health.log_empty') ?></p>
<?php else: ?>
        <pre class="health-log" id="health-log-lines" tabindex="0"><?= $e(implode("\n", $report['log'])) ?></pre>
<?php endif; ?>
    </section>
<?php endif; ?>
</main>
<script id="health-i18n" type="application/json"><?= json_encode($strings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
