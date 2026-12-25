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
 * @var list<array{file: string, url: string, thumb: ?array{src: string, srcset: string}, main: bool, credit: ?string}> $pictures the gallery (#217)
 * @var ?string $shopUrl the set's LEGO shop page (#217), null for other brands
 * @var bool $pictureCredit whether the main picture is Rebrickable's (#217)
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
            <figure class="set-picture-box">
                <img class="set-picture" src="<?= $e($set['image']) ?>" alt="">
                <?php if (!empty($pictureCredit)): /* #217: Rebrickable's set picture */ ?>
                <figcaption class="set-picture-credit"><?= $t('pictures.credit') ?> <a href="https://rebrickable.com/" rel="noopener noreferrer">Rebrickable</a></figcaption>
                <?php endif; ?>
            </figure>
        <?php endif; ?>
        <div>
            <h2 class="page-title set-title"><?= $e($set['title']) ?></h2>
            <?php $labelKind = 'set'; $labelValue = $set['id']; include __DIR__ . '/label-button.php'; /* labels (#35) */ ?>
            <p id="set-incomplete" class="set-incomplete"<?= $missingTotal === 0 ? ' hidden' : '' ?>><a href="missing.php"><?= $t('missing.incomplete', [$missingTotal]) ?></a></p>
            <?php if (!empty($noCobiManuals)): /* #207 */ ?>
            <p id="set-no-cobi-manuals" class="set-note"><?= $t('setpage.no_cobi_manuals', [$set['number']]) ?></p>
            <?php endif; ?>
            <p class="set-facts">#<?= $e($set['number']) ?><?php foreach (['year', 'theme', 'pieces'] as $key): if (($meta?->get($key) ?? '') !== ''): ?> · <?= $t("setpage.$key", [(string) $meta->get($key)]) ?><?php endif; endforeach; ?></p>
            <?php if (($shopUrl ?? null) !== null): /* #217: opened in the browser, never fetched by Studstash */ ?>
            <p class="set-shop"><a id="set-shop" class="btn" href="<?= $e($shopUrl) ?>" target="_blank" rel="noopener noreferrer"><?= $t('pictures.shop') ?></a></p>
            <?php endif; ?>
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

    <?php if (count($pictures ?? []) > 1 || ($advanced && ($pictures ?? null) !== null)): /* the set's pictures (#217) */ ?>
    <section id="set-gallery" class="set-gallery" data-id="<?= $e($set['id']) ?>" aria-labelledby="set-gallery-title">
        <h3 id="set-gallery-title" class="set-parts-title"><?= $t('pictures.title') ?></h3>
        <?php if ($pictures !== []): ?>
        <ul class="picture-list">
            <?php foreach ($pictures as $picture): ?>
            <li class="picture-item<?= $picture['main'] ? ' picture-item--main' : '' ?>">
                <span class="picture-plate"><img loading="lazy" decoding="async" src="<?= $e($picture['thumb']['src'] ?? $picture['url']) ?>"<?= isset($picture['thumb']) ? ' srcset="' . $e($picture['thumb']['srcset']) . '"' : '' ?> alt=""></span>
                <?php if ($picture['credit'] === 'rebrickable'): ?>
                <span class="picture-note"><?= $t('pictures.credit') ?> Rebrickable</span>
                <?php elseif ($picture['credit'] === 'hand'): ?>
                <span class="picture-note"><?= $t('pictures.by_hand') ?></span>
                <?php endif; ?>
                <?php if ($picture['main']): ?>
                <strong class="picture-main-label"><?= $t('pictures.main') ?></strong>
                <?php elseif ($advanced): /* #217: a choice by hand that no backfill overwrites */ ?>
                <button class="btn btn-small picture-use" type="button" data-file="<?= $e($picture['file']) ?>"><?= $t('pictures.use_as_main') ?></button>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php if ($advanced): /* adding pictures changes data (#14) */ ?>
        <div id="picture-drop" class="picture-drop">
            <label class="btn" for="picture-files"><?= $t('pictures.add') ?></label>
            <input id="picture-files" class="picture-files" type="file" accept="image/jpeg,image/png" multiple aria-describedby="picture-help">
            <p id="picture-help" class="picture-help"><?= $t('pictures.add_help') ?></p>
        </div>
        <?php endif; ?>
        <p id="picture-status" class="set-status" role="status" aria-live="polite"></p>
        <?php if ($advanced && ($shopUrl ?? null) !== null): ?>
        <form id="shop-form" class="set-shop-form">
            <label class="section-title" for="shop-url"><?= $t('pictures.shop_label') ?></label>
            <div class="set-quantity-row">
                <input id="shop-url" name="url" type="url" maxlength="500" value="<?= $e($shopUrl) ?>" aria-describedby="shop-help">
                <button class="btn" type="submit"><?= $t('pictures.shop_save') ?></button>
            </div>
            <p id="shop-help" class="picture-help"><?= $t('pictures.shop_help') ?></p>
            <p id="shop-status" class="set-status" role="status" aria-live="polite"></p>
        </form>
        <?php endif; ?>
        <script id="pictures-i18n" type="application/json"><?= json_encode($pictureStrings ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    </section>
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
