<?php
/**
 * The collection page inside the layout. Variables come from Page::index(); every value is
 * escaped with $e or $t.
 *
 * @var list<array<string, mixed>> $sets the cards of the first page
 * @var list<array<string, mixed>> $allSets every set (the filters)
 * @var string $sort the order of the cards (#151)
 * @var list<string> $sorts the orders to choose from in advanced mode
 * @var ?int $next the offset of the next page, null on the last one
 * @var string $moreUrl the no-script link to a page with more cards
 * @var ?array{kind: string, detail: string} $diag
 * @var bool $showSold
 * @var int $nSold
 * @var int $nVisible
 * @var list<string> $sources the enabled sources, offered in advanced mode (#52)
 * @var array<string, string> $offered the switched-off sources that might have a set without instructions (#225)
 * @var array<string, string> $brands slug => name, every brand (adding by hand, #61)
 * @var array<string, string> $setBrands slug => name, the brands of the sets (the filter, #61)
 * @var array<string, array{name: string, mandatory: bool, values: list<string>}> $tagGroups (#20)
 * @var bool $advanced advanced mode (#14): card menus and the sold filter
 * @var \Closure(string): string $e
 * @var \Closure(string, array): string $t
 */
?><main id="main" class="page">
<h2 class="page-title"><?= $t('sets.title') ?></h2>
<p class="page-intro"><?= $t('sets.intro') ?></p>
<div class="toolbar page-bar">
    <div class="search-row">
        <label class="visually-hidden" for="search"><?= $t('search.label') ?></label>
        <input id="search" type="search" placeholder="<?= $t('search.placeholder') ?>" autocomplete="off">
        <?php if (count($setBrands) > 1): ?>
        <label class="visually-hidden" for="brand-filter"><?= $t('brands.label') ?></label>
        <select id="brand-filter">
            <option value=""><?= $t('brands.all') ?></option>
            <?php foreach ($setBrands as $slug => $name): ?>
            <option value="<?= $e($slug) ?>"><?= $e($name) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <?php if ($advanced): /* the order of the cards; simple mode keeps the number order (#151) */ ?>
        <label class="visually-hidden" for="sort-order"><?= $t('sort.label') ?></label>
        <select id="sort-order">
            <?php foreach ($sorts as $key): ?>
            <option value="<?= $e($key) ?>"<?= $key === $sort ? ' selected' : '' ?>><?= $t("sort.$key") ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <?php if ($advanced): ?>
        <label class="filter-sold" for="show-sold">
            <input id="show-sold" type="checkbox"<?= $showSold ? ' checked' : '' ?>>
            <span><?= $t('filter.show_sold') ?></span>
            <span id="sold-count" class="filter-sold-count"><?= $t('filter.sold_count', [$nSold]) ?></span>
        </label>
        <?php endif; ?>
        <?php
        // the tags the sets use, for the filter (#20)
        $usedTags = [];
        foreach ($allSets as $s) {
            foreach ($s['tags'] as $g => $v) {
                if (isset($tagGroups[$g])) {
                    $usedTags["$g=$v"] = $tagGroups[$g]['name'] . ': ' . $v;
                }
            }
        }
        ksort($usedTags);
        ?>
        <?php if ($usedTags !== []): ?>
        <label class="visually-hidden" for="tag-filter"><?= $t('tags.filter') ?></label>
        <select id="tag-filter">
            <option value=""><?= $t('tags.filter_all') ?></option>
            <?php foreach ($usedTags as $key => $label): ?>
            <option value="<?= $e($key) ?>"><?= $e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <?php if ($advanced && $tagGroups !== [] && $allSets !== []): ?>
        <button id="select-start" class="btn" type="button"><?= $t('tags.select') ?></button>
        <?php endif; ?>
        <span id="count" class="count"><?= $t($nVisible === 1 ? 'count.set' : 'count.sets', [$nVisible]) ?></span>
    </div>
</div>

<?php if ($allSets === []): ?>
    <?php if ($diag['kind'] === 'no-sets'): ?>
        <p class="empty"><?= $t('empty.no_sets_diag', [$diag['detail']]) ?></p>
    <?php elseif ($diag['kind'] === 'unreadable'): ?>
        <p class="empty"><?= $e($diag['detail']) ?></p>
    <?php elseif ($diag['kind'] === 'missing'): ?>
        <p class="empty"><?= $e($diag['detail']) ?>. <?= $t('empty.check_mount') ?></p>
    <?php else: ?>
        <p class="empty"><?= $t('empty.no_sets') ?></p>
    <?php endif; ?>
<?php else: ?>
    <p class="empty" id="empty-filtered"<?= $nVisible > 0 ? ' hidden' : '' ?>><?= $t('empty.filtered') ?></p>
    <ul class="cards<?= $showSold ? ' show-sold' : '' ?>" id="cards" data-total="<?= (int) $nVisible ?>" data-sold="<?= (int) $nSold ?>">
    <?php foreach ($sets as $i => $set): ?>
    <?php $eager = $i < \Studstash\Page::EAGER_CARDS; include __DIR__ . '/set-card.php'; ?>
    <?php endforeach; ?>
    </ul>
    <?php /* the next cards load when this comes near (public/js/lists.js); without script it is a link (#124) */ ?>
    <p class="show-more-row" id="cards-more"<?= $next === null ? ' hidden' : ' data-next="' . (int) $next . '"' ?>>
        <a class="btn show-more" href="<?= $e($moreUrl) ?>"><?= $t('list.show_more') ?></a>
    </p>
<?php endif; ?>

<button id="add-open" class="fab" type="button" aria-haspopup="dialog" aria-controls="add-dialog" title="<?= $t('add.open') ?>">
    <svg viewBox="0 0 24 24" width="32" height="32" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" fill="none"/></svg>
    <span class="visually-hidden"><?= $t('add.open') ?></span>
</button>

<?php
// brands whose sets download automatically (docs/SOURCES.md): LEGO always, COBI while its source is on (#62)
$autoBrands = ['lego'];
if (in_array('cobi.eu', $sources, true)) {
    $autoBrands[] = 'cobi';
}
$brandLabel = static fn (string $slug, string $name): string => $slug === 'custom' ? $name : (\Studstash\Page::BRAND_LABELS[$slug] ?? $name);
$autoNames = array_map(static fn (string $slug): string => $brandLabel($slug, $brands[$slug] ?? $slug), $autoBrands);
?>
<dialog id="add-dialog" class="dialog" aria-labelledby="add-title" aria-busy="false">
    <h2 id="add-title" class="dialog-title"><?= $t('add.title') ?></h2>
    <p id="brand-pick-label" class="field-label"><?= $t('add.brand') ?></p>
    <div id="brand-pick" class="brand-pick" role="group" aria-labelledby="brand-pick-label" data-auto="<?= $e(json_encode($autoBrands)) ?>">
        <?php foreach ($brands as $slug => $name): ?>
        <button type="button" class="btn brand-chip" data-brand="<?= $e($slug) ?>" aria-pressed="false" data-hue="<?= $slug === 'lego' ? 0 : crc32($slug) % 360 ?>">
            <span class="chip-dot" aria-hidden="true"></span><?= $e($brandLabel($slug, $name)) ?>
        </button>
        <?php endforeach; ?>
    </div>
    <p id="brand-hint" class="hint"><?= count($autoNames) > 1 ? $t('add.brand_hint_two', [$autoNames[0], $autoNames[1]]) : $t('add.brand_hint_one', [$autoNames[0]]) ?></p>
    <form id="add-form" class="add-form" method="dialog" autocomplete="off" novalidate>
        <label class="field-label" for="add-number"><?= $t('add.label') ?></label>
        <input id="add-number" class="big-input" name="set_id" type="text" inputmode="numeric" enterkeyhint="go" spellcheck="false" aria-describedby="add-hint add-error">
        <p id="add-hint" class="hint"><?= $t('add.hint') ?></p>
        <?php if ($advanced && count($sources) > 1): ?>
        <label class="field-label add-source-label" for="add-source"><?= $t('add.source') ?></label>
        <select id="add-source" name="source">
            <option value=""><?= $t('add.source_auto') ?></option>
            <?php foreach ($sources as $source): ?>
            <option value="<?= $e($source) ?>"><?= $e($source) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <div id="add-progress" class="add-progress" role="status" aria-live="polite" hidden>
            <span class="spinner" aria-hidden="true"></span>
            <span id="add-progress-text"></span>
        </div>
        <ul id="add-jobs" class="add-jobs"></ul>
        <div id="add-error" class="add-error" role="alert"></div>
        <div id="add-choices" class="add-choices" role="group" aria-label="<?= $t('add.choose_label') ?>" hidden></div>
        <div id="add-copies" class="add-choices" hidden></div>
        <div id="add-tags" class="add-tags" hidden></div>
        <?php if ($advanced && $offered !== []) { include __DIR__ . '/other-sources.php'; } ?>
        <div class="dialog-actions">
            <button id="add-cancel" class="btn btn-big" type="button"><?= $t('add.cancel') ?></button>
            <button id="add-submit" class="btn btn-primary btn-big" type="submit"><?= $t('add.submit') ?></button>
        </div>
    </form>
    <form id="manual-form" class="add-form" autocomplete="off" novalidate hidden>
        <fieldset id="manual-fields" class="manual-fields">
            <?php if ($advanced): ?>
            <label class="field-label" for="manual-brand"><?= $t('manual.brand') ?></label>
            <select id="manual-brand" name="brand">
            <?php foreach ($brands as $slug => $name): ?>
                <option value="<?= $e($slug) ?>"<?= $slug === 'custom' ? ' selected' : '' ?>><?= $e($name) ?></option>
            <?php endforeach; ?>
                <option value="__new"><?= $t('manual.new_brand') ?></option>
            </select>
            <?php else: ?>
            <input id="manual-brand" name="brand" type="hidden" value="custom">
            <?php endif; ?>
            <div id="manual-new-brand" hidden>
                <label class="field-label" for="manual-brand-name"><?= $t('manual.brand_name') ?></label>
                <input id="manual-brand-name" type="text" maxlength="60">
            </div>
            <label class="field-label" for="manual-name"><?= $t('manual.name') ?></label>
            <input id="manual-name" name="name" type="text" maxlength="200">
            <label class="field-label" for="manual-number"><?= $t('manual.number') ?></label>
            <input id="manual-number" name="number" type="text" maxlength="64" spellcheck="false" aria-describedby="manual-number-hint">
            <p id="manual-number-hint" class="hint"><?= $t('manual.number_hint') ?></p>
            <label class="field-label" for="manual-files"><?= $t('manual.files') ?></label>
            <input id="manual-files" name="instructions[]" type="file" multiple accept=".pdf,application/pdf,.jpg,.jpeg,image/jpeg" aria-describedby="manual-files-hint">
            <p id="manual-files-hint" class="hint"><?= $t('manual.files_hint') ?></p>
            <label class="field-label" for="manual-cover"><?= $t('manual.cover') ?></label>
            <input id="manual-cover" name="cover" type="file" accept=".jpg,.jpeg,.png,image/jpeg,image/png">
        </fieldset>
        <div id="manual-progress" class="add-progress" role="status" aria-live="polite" hidden>
            <span class="spinner" aria-hidden="true"></span>
            <span id="manual-progress-text"></span>
        </div>
        <div id="manual-error" class="add-error" role="alert"></div>
        <div class="dialog-actions">
            <button id="manual-cancel" class="btn btn-big" type="button"><?= $t('add.cancel') ?></button>
            <button id="manual-submit" class="btn btn-primary btn-big" type="submit"><?= $t('manual.submit') ?></button>
        </div>
    </form>
</dialog>
<?php if ($advanced): ?>
<div id="select-bar" class="select-bar" hidden>
    <span id="select-count" role="status" aria-live="polite"></span>
    <button id="select-tag" class="btn btn-primary" type="button" disabled><?= $t('tags.tag_selected') ?></button>
    <button id="select-cancel" class="btn" type="button"><?= $t('tags.select_done') ?></button>
</div>
<?php endif; ?>

<dialog id="tag-dialog" class="dialog" aria-labelledby="tag-title">
    <form id="tag-form" method="dialog" novalidate>
        <h2 id="tag-title" class="dialog-title"><?= $t('tags.edit_title') ?></h2>
        <p id="tag-for" class="hint"></p>
        <?php foreach ($tagGroups as $slug => $group): ?>
        <label class="field-label" for="tag-<?= $e($slug) ?>"><?= $e($group['name']) ?></label>
        <select id="tag-<?= $e($slug) ?>" class="tag-select" data-group="<?= $e($slug) ?>">
            <option value="__keep"><?= $t('tags.keep') ?></option>
            <option value=""><?= $t('tags.no_tag') ?></option>
            <?php foreach ($group['values'] as $value): ?>
            <option value="<?= $e($value) ?>"><?= $e($value) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endforeach; ?>
        <div id="tag-error" class="add-error" role="alert"></div>
        <div class="dialog-actions">
            <button id="tag-cancel" class="btn btn-big" type="button"><?= $t('add.cancel') ?></button>
            <button id="tag-save" class="btn btn-primary btn-big" type="submit"><?= $t('tags.save') ?></button>
        </div>
    </form>
</dialog>
<?php if ($advanced && $offered !== []): /* the switched-off sources for one set without instructions (#225) */ ?>
<dialog id="other-dialog" class="dialog" aria-labelledby="other-dialog-title">
    <h2 id="other-dialog-title" class="dialog-title"></h2>
    <?php include __DIR__ . '/other-sources.php'; ?>
    <div class="dialog-actions">
        <button id="other-close" class="btn btn-big" type="button"><?= $t('add.close') ?></button>
    </div>
</dialog>
<?php endif; ?>
<script id="tag-groups" type="application/json"><?= json_encode($tagGroups, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
</main>
