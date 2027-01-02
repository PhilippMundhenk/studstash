<?php
/**
 * One set card of the collection page and of its next pages (#124). Variables: $set, $eager (a card
 * of the first screenful: its pictures load at once), $tagGroups, $advanced, $offered (the switched-off
 * sources that might have a set without instructions, #225), $e, $t.
 *
 * @var array<string, mixed> $set
 * @var bool $eager
 */
?><li class="card<?= $set['sold'] ? ' is-sold' : '' ?>" data-id="<?= $e($set['id']) ?>" data-number="<?= $e($set['number']) ?>" data-brand="<?= $e($set['brand']) ?>" data-tags="<?= $e(implode('|', array_map(fn ($g, $v) => "$g=$v", array_keys($set['tags']), $set['tags']))) ?>" data-title="<?= $e(mb_strtolower($set['title'])) ?>">
    <div class="card-image">
        <?php /* the picture opens the set page; the title is the same link for keyboards and screen readers (#127) */ ?>
        <a class="card-image-link" href="set.php?id=<?= $e(rawurlencode($set['id'])) ?>" tabindex="-1" aria-hidden="true">
        <?php if ($set['image'] !== null): ?>
            <?php if ($set['image_thumb'] !== null): ?>
                <img <?= $eager ? 'fetchpriority="high"' : 'loading="lazy" decoding="async"' ?> src="<?= $e($set['image_thumb']['src']) ?>" srcset="<?= $e($set['image_thumb']['srcset']) ?>" alt="">
            <?php else: ?>
                <img <?= $eager ? 'fetchpriority="high"' : 'loading="lazy" decoding="async"' ?> src="<?= $e($set['image']) ?>" alt="">
            <?php endif; ?>
        <?php else: ?>
            <span class="no-image"><?= $t('card.no_image') ?></span>
        <?php endif; ?>
        </a>
        <?php /* below the picture, never over it (#161): the booklets, then the badges */ ?>
        <div class="card-extras">
        <?php if ($set['instructions'] !== []): ?>
            <?php /* the booklets as a strip over the bottom of the picture (#127): at most four, then +N */ ?>
            <div class="instructions">
            <?php foreach (array_slice($set['instructions'], 0, count($set['instructions']) > 4 ? 3 : 4) as $i => $instr): ?>
                <a class="instruction" href="viewer.php?id=<?= $e(rawurlencode($set['id'])) ?>&amp;doc=<?= $i + 1 ?>">
                    <?php if ($instr['thumb'] !== null): ?>
                        <img <?= $eager ? '' : 'loading="lazy" decoding="async" ' ?>src="<?= $e($instr['thumb_small']['src'] ?? $instr['thumb']) ?>"<?= isset($instr['thumb_small']) ? ' srcset="' . $e($instr['thumb_small']['srcset']) . '"' : '' ?> alt="">
                    <?php else: ?>
                        <span class="pdf-badge">PDF</span>
                    <?php endif; ?>
                    <span class="visually-hidden"><?= $t('card.instruction_n', [$i + 1, $set['number']]) ?></span>
                </a>
            <?php endforeach; ?>
            <?php if (count($set['instructions']) > 4): ?>
                <a class="booklet-more" href="set.php?id=<?= $e(rawurlencode($set['id'])) ?>"><span aria-hidden="true">+<?= count($set['instructions']) - 3 ?></span><span class="visually-hidden"><?= $t('card.more_booklets', [count($set['instructions']) - 3]) ?></span></a>
            <?php endif; ?>
            </div>
        <?php else: ?>
            <?php /* no booklets: a small badge in the same place (#127); warning-coloured once the sources were searched */ ?>
            <span class="instructions-empty<?= $set['no_instructions'] ? ' missing-badge' : '' ?>"><?= $t('card.no_instructions_found') ?></span>
        <?php endif; ?>
        <span class="brand-badge"><?= $e($set['brand_name'] !== $set['brand'] ? $set['brand_name'] : \Studstash\Page::brandLabel($set['brand'])) ?></span>
        <?php if ($set['quantity'] > 1): ?>
            <span class="copies-badge"><span aria-hidden="true">&times;<?= (int) $set['quantity'] ?></span><span class="visually-hidden"><?= $t('card.copies', [$set['quantity']]) ?></span></span>
        <?php endif; ?>
        <?php if ($set['missing'] > 0): ?>
            <a class="incomplete-badge" href="set.php?id=<?= $e(rawurlencode($set['id'])) ?>"><?= $t('card.incomplete', [$set['missing']]) ?></a>
        <?php endif; ?>
        <?php if ($set['sold']): ?>
            <span class="sold-badge"><?= $t('card.sold_badge') ?></span>
        <?php endif; ?>
        <?php if (($set['new_instructions'] ?? null) !== null): /* #212: instructions came later */ ?>
            <span class="new-instructions-badge"><?= $t('card.new_instructions') ?></span>
        <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <div class="card-header">
            <div class="card-meta">
                <div class="card-id">#<?= $e($set['number']) ?><?php if ($set['sold'] && $set['sold_on'] !== null): ?><span class="card-sold-on"> &middot; <?= $t('card.sold_on', [$set['sold_on']]) ?></span><?php endif; ?></div>
                <h2 class="card-title"><a class="card-link" href="set.php?id=<?= $e(rawurlencode($set['id'])) ?>"><?= $e($set['title']) ?></a></h2>
            </div>
            <?php if ($advanced): ?>
            <div class="card-menu">
                <button class="card-menu-btn icon-btn" type="button" aria-haspopup="true" aria-expanded="false" aria-label="<?= $t('card.menu_for', [$set['number']]) ?>" title="<?= $t('card.more_actions') ?>">
                    <span class="dots" aria-hidden="true">&#8942;</span>
                </button>
                <div class="card-menu-popover" role="menu" hidden>
                    <?php if ($tagGroups !== []): ?>
                    <button class="card-menu-item card-tags-edit" role="menuitem" type="button"><?= $t('tags.edit') ?></button>
                    <?php endif; ?>
                    <a class="card-menu-item card-set-page" role="menuitem" href="set.php?id=<?= $e(rawurlencode($set['id'])) ?>"><?= $t('menu.set_page') ?></a>
                    <button class="card-menu-item card-rename" role="menuitem" type="button"><?= $t('menu.rename') ?></button>
                    <?php foreach ($set['instructions'] as $i => $instr): ?>
                        <a class="card-menu-item" role="menuitem" href="<?= $e($instr['pdf']) ?>" download><?= count($set['instructions']) === 1 ? $t('card.download_pdf') : $t('card.download_pdf_n', [$i + 1]) ?></a>
                    <?php endforeach; ?>
                    <?php foreach ($set['links'] as $link): ?>
                        <a class="card-menu-item" role="menuitem" href="<?= $e($link['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($link['label']) ?></a>
                    <?php endforeach; ?>
                    <button class="card-menu-item card-sold" role="menuitem" type="button"><?= $t($set['sold'] ? 'menu.mark_unsold' : 'menu.mark_sold') ?></button>
                    <button class="card-menu-item card-menu-item--danger card-delete" role="menuitem" type="button"><?= $t('menu.delete') ?></button>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php $chips = array_filter($set['tags'], fn ($g) => isset($tagGroups[$g]), ARRAY_FILTER_USE_KEY); ?>
        <?php if ($chips !== []): ?>
        <ul class="card-tags">
            <?php foreach ($chips as $g => $v): ?>
            <li class="tag-chip"><span class="tag-chip-group"><?= $e($tagGroups[$g]['name']) ?></span> <?= $e($v) ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php if ($set['instructions'] === [] && $set['no_instructions'] && $advanced && $set['where_to_look'] !== []): ?>
            <p class="where-to-look"><?= $t('card.where_to_look') ?>
                <?php foreach ($set['where_to_look'] as $i => $link): ?><?= $i > 0 ? ' · ' : ' ' ?><a href="<?= $e($link['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($link['label']) ?></a><?php endforeach; ?>
            </p>
            <?php if (($offered ?? []) !== [] && $set['brand'] === 'lego'): /* #225: ask a switched-off source about this set */ ?>
            <button class="btn other-open" type="button" data-id="<?= $e($set['id']) ?>" data-number="<?= $e($set['number']) ?>"><?= $t('other.open') ?></button>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</li>
