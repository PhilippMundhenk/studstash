<?php
/**
 * The instructions viewer (#25, #84): the page fills the screen and every control is a translucent
 * overlay that fades out (the layout is "bare": no brand bar, no footer). Variables come from
 * ViewerPage::render(); every value is escaped with $e or $t. public/js/viewer.js draws the pages
 * into the canvases and runs the overlays.
 *
 * @var ?array<string, mixed> $set Library::info(), null when the set does not exist
 * @var list<array{kind: string, url: string, file: string, pages: list<string>}> $docs
 * @var ?array{kind: string, url: string, file: string, pages: list<string>} $doc the one shown
 * @var int $number its position in $docs, from 1
 * @var array<string, string> $strings
 * @var string $assetVersion
 * @var \Closure(string): string $e
 * @var \Closure(string, array): string $t
 */
$icon = static fn (string $d): string => '<svg viewBox="0 0 24 24" width="28" height="28" aria-hidden="true" focusable="false"><path d="' . $d . '" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" fill="none"/></svg>';
?><link rel="stylesheet" href="css/viewer.css?v=<?= $e($assetVersion) ?>">
<?php if ($set === null || $doc === null): ?>
<main id="main" class="page">
    <p><a class="btn" href="./"><?= $t('viewer.back') ?></a></p>
    <p class="empty"><?= $t($set === null ? 'viewer.not_found' : 'viewer.no_doc') ?></p>
</main>
<?php else: ?>
<main id="main" class="viewer-page">
    <?php /* data-tag: the bookmark of a tag value (#20) goes here later; today the page is remembered per set and per browser */ ?>
    <div id="viewer" class="viewer" data-kind="<?= $e($doc['kind']) ?>" data-src="<?= $e($doc['url']) ?>" data-set="<?= $e($set['id']) ?>" data-doc="<?= $e($doc['file']) ?>" data-tag="" data-pages="<?= $e((string) json_encode($doc['pages'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>">
        <div id="viewer-stage" class="viewer-stage" tabindex="0" role="group" aria-label="<?= $t('viewer.stage') ?>">
            <div class="viewer-pages">
                <canvas id="viewer-canvas" role="img" aria-label="<?= $t('viewer.loading') ?>" hidden></canvas>
                <canvas id="viewer-canvas-2" role="img" aria-hidden="true" hidden></canvas>
            </div>
            <p id="viewer-message" class="viewer-message" role="status"><?= $t('viewer.loading') ?></p>
        </div>

        <div id="viewer-ui" class="viewer-ui">
            <a class="viewer-btn viewer-back" href="./" aria-label="<?= $t('viewer.back') ?>" title="<?= $t('viewer.back') ?>"><?= $icon('M19 12H5m6-6-6 6 6 6') ?></a>

            <div class="viewer-menu">
                <button id="viewer-menu-btn" class="viewer-btn" type="button" aria-expanded="false" aria-controls="viewer-menu-panel" aria-label="<?= $t('viewer.menu') ?>" title="<?= $t('viewer.menu') ?>"><?= $icon('M4 7h16M4 12h16M4 17h16') ?></button>
                <div id="viewer-menu-panel" class="viewer-menu-panel" hidden>
                    <h1 class="viewer-title"><span class="viewer-number">#<?= $e($set['number']) ?></span> <?= $e($set['title']) ?></h1>
                    <?php if (count($docs) > 1): ?>
                    <nav class="viewer-docs" aria-label="<?= $t('viewer.docs_label') ?>">
                        <?php foreach ($docs as $i => $d): ?>
                            <a class="viewer-item" href="viewer.php?id=<?= $e(rawurlencode($set['id'])) ?>&amp;doc=<?= $i + 1 ?>"<?= $i + 1 === $number ? ' aria-current="page"' : '' ?>><?= !empty($d['extra']) ? $t('viewer.extra_booklet') : $t('viewer.booklet_n', [$i + 1]) ?></a>
                        <?php endforeach; ?>
                    </nav>
                    <?php endif; ?>
                    <?php if ($doc['kind'] === 'pdf'): ?>
                        <a class="viewer-item" href="<?= $e($doc['url']) ?>" download><?= $t('card.download_pdf') ?></a>
                    <?php endif; ?>
                    <button id="viewer-fit" class="viewer-item" type="button" aria-pressed="false" disabled><?= $t('viewer.fit_width') ?></button>
                    <button id="viewer-spread" class="viewer-item" type="button" aria-pressed="false" disabled><?= $t('viewer.two_pages') ?></button>
                    <button id="viewer-fullscreen" class="viewer-item" type="button" aria-pressed="false" hidden><?= $t('viewer.fullscreen') ?></button>
                    <div class="viewer-zoom" role="group" aria-label="<?= $t('viewer.zoom') ?>">
                        <button id="viewer-zoom-out" class="viewer-item" type="button" disabled aria-label="<?= $t('viewer.zoom_out') ?>">&minus;</button>
                        <button id="viewer-zoom-in" class="viewer-item" type="button" disabled aria-label="<?= $t('viewer.zoom_in') ?>">+</button>
                    </div>
                </div>
            </div>

            <button id="viewer-prev" class="viewer-btn viewer-edge viewer-edge--prev" type="button" disabled aria-label="<?= $t('viewer.prev') ?>"><?= $icon('M15 4 7 12l8 8') ?></button>
            <button id="viewer-next" class="viewer-btn viewer-edge viewer-edge--next" type="button" disabled aria-label="<?= $t('viewer.next') ?>"><?= $icon('m9 4 8 8-8 8') ?></button>

            <div class="viewer-bottom">
                <form id="viewer-jump" class="viewer-jump" novalidate>
                    <span id="viewer-status" class="viewer-status" role="status" aria-live="polite"></span>
                    <label class="visually-hidden" for="viewer-page"><?= $t('viewer.page_label') ?></label>
                    <input id="viewer-page" type="number" min="1" step="1" inputmode="numeric" disabled>
                    <button class="viewer-go" type="submit"><?= $t('viewer.go') ?></button>
                </form>
            </div>
        </div>

        <p id="viewer-resume" class="viewer-resume" role="status" hidden>
            <span id="viewer-resume-text"></span>
            <button id="viewer-restart" class="viewer-go" type="button"><?= $t('viewer.from_start') ?></button>
        </p>
    </div>
    <noscript><p class="empty"><?= $t('viewer.no_script') ?></p></noscript>
</main>
<?php endif; ?>
<script id="viewer-i18n" type="application/json"><?= json_encode($strings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
