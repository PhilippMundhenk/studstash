<?php

declare(strict_types=1);

namespace Studstash;

/**
 * Renders the instructions viewer (public/viewer.php, src/templates/viewer.php, public/js/viewer.js)
 * for one set (#25): one of its PDFs, or its page scans when there is no PDF.
 *
 * The page is addressed by set id and the number of the instructions (`doc`, from 1, the order of
 * the card), never by a file name, so no path comes from the request.
 */
final class ViewerPage
{
    /** Keys public/js/viewer.js uses; they go into the page's own JSON (#viewer-i18n). */
    public const JS_KEYS = [
        'viewer.page_of', 'viewer.pages_of', 'viewer.loading', 'viewer.failed', 'viewer.resumed',
    ];

    /**
     * @param array<string, string> $cookie
     * @return array{0: int, 1: string} HTTP status and the page
     */
    public static function render(Library $library, I18n $i18n, array $cookie, string $assetVersion, string $rawId, string $rawDoc = '1', ?Mode $mode = null): array
    {
        $id = SetId::parse($rawId);
        $dir = $id === null ? null : $library->dirOf($id);
        $set = $dir === null ? null : $library->info($dir, $id);
        $docs = $set === null ? [] : self::documents($set, Files::list((string) $dir), $library, (string) $dir);
        $number = preg_match('/^[0-9]{1,3}$/', $rawDoc) ? (int) $rawDoc : 0;
        $doc = $docs[$number - 1] ?? null;
        $strings = [];
        foreach (self::JS_KEYS as $key) {
            $strings[$key] = $i18n->t($key);
        }
        $title = $set === null ? $i18n->t('viewer.not_found') : $set['title'];
        $html = Page::render('viewer', [
            'set' => $set, 'docs' => $docs, 'doc' => $doc, 'number' => $number, 'strings' => $strings, 'assetVersion' => $assetVersion,
        ], $i18n, $cookie, $assetVersion, 'sets', ['js/viewer.js'], $title, $mode, $doc !== null);
        return [$doc === null ? 404 : 200, $html];
    }

    /**
     * What can be opened: the instruction PDFs of the set and, when it has none, its page scans
     * (scan-001.jpg from the scan archive, page-001.jpg photos of a booklet) as pictures.
     *
     * @param array<string, mixed> $set Library::info()
     * @param list<string> $files
     * @return list<array{kind: string, url: string, file: string, pages: list<string>}>
     */
    private static function documents(array $set, array $files, Library $library, string $dir): array
    {
        $docs = [];
        foreach ($set['instructions'] as $instruction) {
            $docs[] = ['kind' => 'pdf', 'url' => $instruction['pdf'], 'file' => rawurldecode(basename($instruction['pdf'])), 'pages' => [], 'extra' => $instruction['extra'] ?? false];
        }
        if ($docs === []) {
            $scans = array_values(preg_grep('/^(scan|page)-\d+\.jpe?g$/i', $files) ?: []);
            usort($scans, 'strnatcmp');
            if ($scans !== []) {
                $base = $library->publicUrl($dir);
                $docs[] = ['kind' => 'images', 'url' => '', 'file' => 'scans', 'pages' => array_map(fn (string $f): string => $base . '/' . rawurlencode($f), $scans)];
            }
        }
        return $docs;
    }
}
