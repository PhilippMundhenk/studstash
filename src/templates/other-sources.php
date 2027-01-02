<?php
/**
 * The switched-off sources that might have a set without instructions (#225), in the add dialog
 * and in the dialog of a card. Nothing is fetched from them without the person's click:
 * public/js/other-sources.js asks one source about one set (api.php?action=source_look), then
 * downloads it for this set only (action=download with once=1), or switches the source on for
 * every set (settings-api.php). Advanced mode only (no admin controls in simple mode, docs/UX.md).
 * Variables: $offered (name => settings key, SourceChain::offered()), $e, $t.
 *
 * @var array<string, string> $offered
 */
$reasons = ['archive_org' => 'other.reason.archive_org', 'brickinstructions' => 'settings.sources.brickinstructions.help'];
?><section class="other-sources" data-other hidden>
    <h3 class="section-title"><?= $t('other.title') ?></h3>
    <p class="other-kept" hidden></p>
    <p class="hint"><?= $t('other.intro') ?></p>
    <ul class="other-list">
    <?php foreach ($offered as $name => $key): ?>
        <li class="other-source" data-source="<?= $e($name) ?>" data-key="<?= $e($key) ?>">
            <strong class="other-name"><?= $e($name) ?></strong>
            <p class="hint other-reason"><?= $t($reasons[$key]) ?></p>
            <div class="other-actions">
                <button class="btn other-look" type="button"><?= $t('other.look', [$name]) ?></button>
                <button class="btn btn-primary other-get" type="button" hidden><?= $t('other.get', [$name]) ?></button>
                <button class="btn other-enable" type="button"><?= $t('other.enable') ?></button>
            </div>
            <p class="other-result" role="status" aria-live="polite"></p>
        </li>
    <?php endforeach; ?>
    </ul>
</section>
