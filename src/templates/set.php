<?php
/**
 * One set inside the layout: its copies and its parts list. Variables come from SetPage::render();
 * every value is escaped with $e or $t.
 *
 * @var ?array<string, mixed> $set Library::info(), null when the set does not exist
 * @var ?\Studstash\Meta $meta
 * @var ?array{meta: array<string, string>, rows: list<array<string, mixed>>} $parts
 * @var array<string, array{name: string, rgb: string}> $colors
 * @var array<string, string> $names part or figure number => name
 * @var array<string, string> $images "part<TAB>color" => URL (only whether one exists matters here)
 * @var list<array<string, mixed>> $adjust lines of parts-adjust.tsv
 * @var array<string, int> $missing missing pieces by inventory line (MissingParts::key)
 * @var int $missingTotal
 * @var array<string, string> $binOf "part<TAB>color" => the bin it goes into (#45)
 * @var array<string, bool> $figImages minifigure number => whether the catalog has its picture
 * @var bool $catalogReady whether the catalog is installed
 * @var array<string, string> $corrections strings of corrections.js
 * @var ?array<string, mixed> $model3d the 3D block (#42), ModelPage::block()
 * @var array<string, string> $strings
 * @var ?\Studstash\Labels $labels labels (#35), null or off: no label UI
 * @var string $assetVersion
 * @var \Closure(string): string $e
 * @var \Closure(string, array): string $t
 */
?><link rel="stylesheet" href="css/parts.css?v=<?= $e($assetVersion) ?>">
<link rel="stylesheet" href="css/set.css?v=<?= $e($assetVersion) ?>">
<link rel="stylesheet" href="css/corrections.css?v=<?= $e($assetVersion) ?>">
<link rel="stylesheet" href="css/picker.css?v=<?= $e($assetVersion) ?>">
<main id="main" class="page set-page">
    <?php /* back to where the set was opened from (set.js uses the referrer); the collection otherwise (#120) */ ?>
    <p><a id="set-back" class="set-back" href="./"><?= $t('setpage.back') ?></a></p>
<?php if ($set === null): ?>
    <p class="empty"><?= $t('setpage.not_found') ?></p>
<?php else: ?>
    <div class="set-head">
        <?php if ($set['image'] !== null): ?>
            <img class="set-picture" src="<?= $e($set['image']) ?>" alt="">
        <?php endif; ?>
        <div>
            <h2 class="page-title set-title"><?= $e($set['title']) ?></h2>
            <?php $labelKind = 'set'; $labelValue = $set['id']; include __DIR__ . '/label-button.php'; /* labels (#35) */ ?>
            <p id="set-incomplete" class="set-incomplete"<?= $missingTotal === 0 ? ' hidden' : '' ?>><a href="missing.php"><?= $t('missing.incomplete', [$missingTotal]) ?></a></p>
            <?php if (($set['new_instructions'] ?? null) !== null): /* #212 */ ?>
            <p id="set-new-instructions" class="set-new-instructions"><?= $t('setpage.new_instructions', [\Studstash\Page::when($set['new_instructions'])]) ?></p>
            <?php endif; ?>
            <?php if (!empty($noCobiManuals)): /* #207 */ ?>
            <p id="set-no-cobi-manuals" class="set-note"><?= $t('setpage.no_cobi_manuals', [$set['number']]) ?></p>
            <?php endif; ?>
            <p class="set-facts">#<?= $e($set['number']) ?><?php foreach (['year', 'theme', 'pieces'] as $key): if (($meta?->get($key) ?? '') !== ''): ?> · <?= $t("setpage.$key", [(string) $meta->get($key)]) ?><?php endif; endforeach; ?></p>
            <?php if ($advanced): /* changing the copies is an advanced-mode change (#14) */ ?>
            <form id="quantity-form" class="set-quantity" data-id="<?= $e($set['id']) ?>">
                <label class="section-title" for="quantity"><?= $t('setpage.quantity_label') ?></label>
                <div class="set-quantity-row">
                    <input id="quantity" name="quantity" type="number" min="1" max="<?= \Studstash\Library::MAX_QUANTITY ?>" step="1" value="<?= (int) $set['quantity'] ?>" required>
                    <button class="btn btn-primary" type="submit"><?= $t('setpage.save') ?></button>
                </div>
                <p id="quantity-status" class="set-status" role="status" aria-live="polite"></p>
            </form>
            <?php else: ?>
            <p class="set-quantity"><span class="section-title"><?= $t('setpage.quantity_label') ?></span> <strong id="quantity-shown"><?= (int) $set['quantity'] ?></strong></p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($set['instructions'] !== []): ?>
    <?php /* the booklet covers as large thumbnails with their name under them, opening the viewer (#128) */ ?>
    <ul class="set-booklets">
        <?php foreach ($set['instructions'] as $i => $instr): ?>
        <li>
            <a class="booklet" href="viewer.php?id=<?= $e(rawurlencode($set['id'])) ?>&amp;doc=<?= $i + 1 ?>">
                <span class="booklet-cover">
                <?php if ($instr['thumb'] !== null): ?>
                    <img <?= $i < 4 ? 'fetchpriority="high"' : 'loading="lazy" decoding="async"' ?> src="<?= $e($instr['thumb_small']['src'] ?? $instr['thumb']) ?>"<?= isset($instr['thumb_small']) ? ' srcset="' . $e($instr['thumb_small']['srcset']) . '"' : '' ?> alt="">
                <?php else: ?>
                    <span class="pdf-badge">PDF</span>
                <?php endif; ?>
                </span>
                <span class="booklet-name"><?= !empty($instr['extra']) ? $t('viewer.extra_booklet') : $t('viewer.booklet_n', [$i + 1]) ?></span>
            </a>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?php include __DIR__ . '/set-model.php'; /* the 3D model (#42) */ ?>

    <section id="set-parts" data-id="<?= $e($set['id']) ?>" aria-labelledby="set-parts-title">
    <h3 id="set-parts-title" class="set-parts-title"><?= $t('setpage.parts') ?></h3>
<?php if ($parts === null || $parts['rows'] === []): ?>
    <p class="empty"><?= $t('setpage.no_parts') ?></p>
<?php else: ?>
    <p class="set-parts-note">
        <span id="counted"><?= $t('setpage.counted', [(int) $set['quantity']]) ?></span>
        <?php if (($parts['meta']['version'] ?? '') !== ''): ?>
            <?= $t('setpage.version', [$parts['meta']['version'], (string) count(preg_split('/\s+/', trim($parts['meta']['versions'] ?? '1')) ?: [1])]) ?>
        <?php endif; ?>
        <a href="parts.php?set=<?= $e(rawurlencode($set['id'])) ?>"><?= $t('setpage.in_library') ?></a>
    </p>
    <p class="set-parts-note"><?= $t('missing.hint') ?></p>
    <p id="missing-status" class="form-status" role="status" aria-live="polite"></p>
    <ul class="parts-list">
    <?php foreach ($parts['rows'] as $row):
        $color = $colors[$row['color']] ?? null;
        $lost = $missing[\Studstash\MissingParts::key($row)] ?? 0;
        $max = $row['quantity'] * (int) $set['quantity'];
        $data = ' data-part="' . $e($row['part']) . '" data-color="' . $e($row['color']) . '" data-spare="' . ($row['spare'] ? '1' : '0') . '" data-kind="' . $e($row['kind']) . '"'; ?>
        <li class="part-row<?= $lost > 0 ? ' part-row--missing' : '' ?>">
            <?php if ($row['kind'] === 'minifig' && ($figImages[$row['part']] ?? false)): ?>
                <img class="part-img" loading="lazy" src="part-image.php?fig=<?= $e(rawurlencode($row['part'])) ?>" alt="" width="64" height="64">
            <?php elseif (isset($images[$row['part'] . "\t" . $row['color']])): ?>
                <img class="part-img" loading="lazy" src="part-image.php?part=<?= $e(rawurlencode($row['part'])) ?>&amp;color=<?= $e(rawurlencode($row['color'])) ?>" alt="" width="64" height="64">
            <?php else: ?>
                <span class="part-img part-img--none" aria-hidden="true"></span>
            <?php endif; ?>
            <div class="part-info">
                <div><span class="part-num"><?= $e($row['part']) ?></span> <span class="part-name"><?= $e($names[$row['part']] ?? '') ?></span></div>
                <?php if ($row['kind'] === 'minifig'): ?>
                    <div class="part-color"><?= $t('setpage.minifig') ?></div>
                <?php else: ?>
                    <div class="part-color"><span class="swatch" data-rgb="<?= $e($color['rgb'] ?? '') ?>"></span><?= $e($color['name'] ?? $row['color']) ?></div>
                    <?php if (isset($binOf[$row['part'] . "\t" . $row['color']])): ?>
                        <div class="part-bin"><?= $t('bins.in_bin', [$binOf[$row['part'] . "\t" . $row['color']]]) ?></div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="part-qty">
                <strong class="qty"><?= (int) $row['quantity'] ?></strong>
                <?php if ($row['spare']): ?><span class="spare"><?= $t('setpage.spare') ?></span><?php endif; ?>
            </div>
            <div class="part-missing">
                <?php if ($advanced): /* marking parts as missing changes data (#14, #81) */ ?>
                <button class="btn btn-small missing-toggle" type="button" aria-pressed="<?= $lost > 0 ? 'true' : 'false' ?>"<?= $data ?>><?= $t('missing.mark') ?></button>
                <?php endif; ?>
                <?php if ($lost > 0 && $max > 1 && $advanced): ?>
                    <label class="missing-count"><input type="number" min="0" max="<?= (int) $max ?>" step="1" value="<?= (int) $lost ?>"<?= $data ?>> <?= $t('missing.of', [$max]) ?></label>
                <?php elseif ($lost > 0): ?>
                    <span class="missing-count"><?= $t('missing.n', [$lost]) ?></span>
                <?php endif; ?>
            </div>
        </li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
    </section>

    <section class="corrections" id="corrections" data-refresh aria-labelledby="corrections-title">
        <h3 id="corrections-title" class="set-parts-title"><?= $t('corrections.title') ?></h3>
        <p class="set-parts-note"><?= $t('corrections.intro') ?></p>
        <?php if ($advanced): ?>
        <label class="corrections-spares">
            <input type="checkbox" data-action="spares" data-set-id="<?= $e($set['id']) ?>"<?= $meta?->get('spares') === 'no' ? '' : ' checked' ?>>
            <?= $t('corrections.count_spares') ?>
        </label>
        <?php else: /* simple mode: the value as text, no disabled checkbox (#130) */ ?>
        <p class="corrections-spares"><?= $t('corrections.count_spares') ?>: <?= $t($meta?->get('spares') === 'no' ? 'settings.off' : 'settings.on') ?></p>
        <?php endif; ?>
        <p id="corrections-status" class="form-status" role="status" aria-live="polite"></p>
        <?php if ($adjust !== []): ?>
        <?php $rows = $adjust; $action = 'adjust_remove'; $key = 'set-id'; $slug = $set['id']; $signed = true; include __DIR__ . '/part-lines.php'; ?>
        <?php endif; ?>
        <?php if ($advanced): ?>
        <form class="corrections-form" data-action="adjust_add">
            <input type="hidden" name="set_id" value="<?= $e($set['id']) ?>">
            <?php $signed = true; $prefix = 'adjust'; include __DIR__ . '/part-fields.php'; ?>
            <label class="field field--check"><input type="checkbox" name="spare" value="1"> <?= $t('corrections.is_spare') ?></label>
            <button class="btn btn-primary" type="submit"><?= $t('corrections.add') ?></button>
            <p class="form-status" role="status" aria-live="polite"></p>
        </form>
        <?php endif; ?>
    </section>
<?php endif; ?>
</main>
<?php include __DIR__ . '/label-dialog.php'; ?>
<script id="corrections-i18n" type="application/json"><?= json_encode($corrections, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script id="set-i18n" type="application/json"><?= json_encode($strings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
