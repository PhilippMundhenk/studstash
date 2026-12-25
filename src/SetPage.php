<?php

declare(strict_types=1);

namespace Studstash;

/** Renders one set's page (src/templates/set.php): its copies (#29), its parts list (#19) with the missing parts (#26). */
final class SetPage
{
    /** Keys public/js/set.js uses; they go into the page's own JSON (#set-i18n). */
    public const JS_KEYS = ['setpage.saved', 'setpage.failed', 'setpage.counted', 'status.network_error', 'missing.failed'];

    /** Keys public/js/pictures.js uses (#217), in #pictures-i18n. */
    public const PICTURE_KEYS = ['pictures.adding', 'pictures.failed', 'pictures.main_failed', 'pictures.not_a_picture', 'pictures.shop_saved', 'pictures.shop_failed', 'status.network_error'];

    /**
     * @param array<string, string> $cookie
     * @param bool $omr omr.enabled: link to the set's page in the LDraw OMR (#203)
     * @param string $studbench the address of Studbench when it is connected (#197), '' otherwise
     * @param bool $cobiManuals sources.cobi_manuals: off, a COBI set without instructions says why (#207)
     * @param string $locale lego.locale, for the default LEGO shop page link (#217)
     * @return array{0: int, 1: string} HTTP status and the page
     */
    public static function render(Library $library, Catalog $catalog, I18n $i18n, array $cookie, string $assetVersion, string $rawId, ?Mode $mode = null, ?Labels $labels = null, bool $omr = false, string $studbench = '', bool $cobiManuals = true, string $locale = 'de-de'): array
    {
        $id = SetId::parse($rawId);
        $dir = $id === null ? null : $library->dirOf($id);
        $info = $dir === null ? null : $library->info($dir, $id);
        $strings = [];
        foreach (self::JS_KEYS as $key) {
            $strings[$key] = $i18n->t($key);
        }
        $vars = [
            'set' => $info, 'strings' => $strings, 'assetVersion' => $assetVersion, 'meta' => null, 'parts' => null,
            'colors' => [], 'names' => [], 'images' => [], 'adjust' => [], 'corrections' => self::correctionStrings($i18n),
            // #207: COBI offers no manuals online; a COBI set without instructions points to adding them by hand
            'noCobiManuals' => !$cobiManuals && $id?->brand === 'cobi' && $info !== null && $info['instructions'] === [],
            'pictures' => null, 'shopUrl' => null, 'pictureCredit' => false, 'pictureStrings' => [],
            'labels' => $labels, 'catalogReady' => false, 'missing' => [], 'missingTotal' => 0, 'figImages' => [], 'binOf' => [], 'model3d' => null,
        ];
        if ($info !== null) {
            $vars['meta'] = $library->meta((string) $dir, $id);
            self::pictures($vars, (string) $dir, $library->publicUrl((string) $dir), $info, $vars['meta'] ?? Meta::parse(''), $id, $locale);
            foreach (self::PICTURE_KEYS as $key) {
                $vars['pictureStrings'][$key] = $i18n->t($key);
            }
            // the 3D models (#42, #203): nothing is fetched, the OMR is only linked to
            $vars['model3d'] = ModelPage::block($library, $id, $i18n, $omr, $studbench);
            $vars['parts'] = PartsInventory::read("$dir/parts.tsv");
            $rows = $vars['parts']['rows'] ?? [];
            $vars['colors'] = $catalog->colors();
            $known = $catalog->parts(array_column($rows, 'part'));
            $vars['names'] = array_map(fn (array $p): string => $p['name'], $known);
            // the bin each part goes into (#45)
            $store = new Bins($library->dataDir);
            $bins = $store->all();
            $resolve = $store->resolver();
            foreach ($bins === [] ? [] : $rows as $r) {
                $slug = $r['kind'] === 'part' ? $resolve($r['part'], $r['color'], $known[$r['part']]['cat_id'] ?? '') : null;
                if ($slug !== null) {
                    $vars['binOf']["{$r['part']}\t{$r['color']}"] = $bins[$slug]['name'] . ($bins[$slug]['location'] !== '' ? ' · ' . $bins[$slug]['location'] : '');
                }
            }
            foreach ($rows as $r) {
                if ($r['kind'] === 'minifig') {
                    $fig = $catalog->minifig($r['part']);
                    $vars['names'][$r['part']] = $fig['name'] ?? '';
                    // a minifigure's picture comes through part-image.php?fig= (#31)
                    $vars['figImages'][$r['part']] = ($fig['img_url'] ?? '') !== '';
                }
            }
            $vars['adjust'] = (new Corrections($library))->list($id->id());
            $vars['catalogReady'] = $catalog->available();
            $vars['images'] = $catalog->partImages(array_map(fn (array $r): array => [$r['part'], $r['color']], [...$rows, ...$vars['adjust']]));
            // missing and lost parts (#26) by inventory line
            foreach (MissingParts::read((string) $dir) as $r) {
                $vars['missing'][MissingParts::key($r)] = $r['quantity'];
            }
            $vars['missingTotal'] = array_sum($vars['missing']);
            $vars['names'] += array_map(fn (array $p): string => $p['name'], $catalog->parts(array_column($vars['adjust'], 'part')));
        }
        $html = Page::render('set', $vars, $i18n, $cookie, $assetVersion, 'sets', array_merge(['js/set.js', 'js/pictures.js', 'js/picker.js', 'js/corrections.js', 'js/missing.js', 'js/ldraw.js'], self::labelScripts($labels, $mode, $cookie)), $info['title'] ?? $i18n->t('setpage.not_found'), $mode);
        return [$info === null ? 404 : 200, $html];
    }

    /**
     * The gallery, the credit of the main picture and the shop link of a set (#217).
     *
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $info Library::info()
     */
    private static function pictures(array &$vars, string $dir, string $base, array $info, Meta $meta, SetId $id, string $locale): void
    {
        $files = Files::list($dir);
        $main = $info['image'] === null ? null : rawurldecode(basename((string) $info['image']));
        $hand = $meta->all('added_picture');
        $vars['pictures'] = array_map(fn (string $file): array => [
            'file' => $file,
            'url' => $base . '/' . rawurlencode($file),
            'thumb' => Thumbnails::urls($dir, $base, $file, $file === $main ? Thumbnails::PICTURE : Thumbnails::COVER),
            'main' => $file === $main,
            'credit' => preg_match('/^' . SetPictures::CATALOG . '\.\w+$/', $file) ? 'rebrickable' : (in_array($file, $hand, true) ? 'hand' : null),
        ], SetPictures::gallery($files, $main));
        $vars['pictureCredit'] = $main !== null && preg_match('/^' . SetPictures::CATALOG . '\.\w+$/', $main) === 1;
        if ($id->brand === 'lego') {
            $url = (string) $meta->get('shop_url');
            $vars['shopUrl'] = preg_match('#^https?://#i', $url) ? $url : LegoSource::shopUrl($id, $locale);
        }
    }

    /**
     * js/labels.js when labels are on and the page is in advanced mode (#35).
     *
     * @param array<string, string> $cookie
     * @return list<string>
     */
    public static function labelScripts(?Labels $labels, ?Mode $mode, array $cookie): array
    {
        return $labels !== null && $labels->enabled && ($mode ?? new Mode(''))->advanced($cookie) ? ['js/labels.js'] : [];
    }

    /** Keys public/js/corrections.js uses, for the pages that load it. @return array<string, string> */
    public static function correctionStrings(I18n $i18n): array
    {
        $out = [];
        foreach (['corrections.saving', 'corrections.failed', 'status.network_error', 'picker.no_results', 'picker.chosen', 'picker.element', 'picker.bricklink', 'picker.lookup_queued', 'picker.lookup_nokey', 'picker.lookup_unknown', 'picker.lookup_failed'] as $key) {
            $out[$key] = $i18n->t($key);
        }
        return $out;
    }
}
