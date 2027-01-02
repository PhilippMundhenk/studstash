<?php

declare(strict_types=1);

namespace Studstash;

/**
 * UI strings in six languages; English is the source and fallback. Each feature keeps its own file
 * per language, src/i18n/<locale>/<area>.json (#94), so parallel work does not touch the same
 * files; they are merged when a language is first used. A single <locale>.json is read too.
 */
final class I18n
{
    /** Shown in the switcher in this order. */
    public const LOCALES = [
        'en' => 'English',
        'de' => 'Deutsch',
        'es' => 'Español',
        'fr' => 'Français',
        'hi' => 'हिन्दी',
        'zh' => '中文',
    ];

    /** Keys the browser script uses. */
    public const JS_KEYS = [
        'rename.save', 'rename.cancel', 'rename.label', 'rename.failed', 'rename.success',
        'delete.confirm', 'delete.success', 'delete.failed',
        'menu.mark_sold', 'menu.mark_unsold', 'card.sold_badge', 'card.sold_on',
        'filter.sold_count', 'sold.success', 'unsold.success', 'sold.failed',
        'status.network_error',
        'add.cancel', 'add.close', 'add.looking_up', 'add.done', 'add.added', 'add.no_instructions',
        'add.error.empty', 'add.error.invalid', 'add.error.not_found', 'add.error.partial', 'add.error.failed', 'add.error.network',
        'add.choose', 'add.pieces', 'add.owned', 'add.already',
        'pin.wrong', 'mode.failed',
        'add.error.source', 'add.another_copy', 'add.copy_added',
        'tags.where', 'tags.for', 'tags.selected',
        'add.files', 'add.storing', 'add.queue_working', 'add.label', 'add.hint', 'add.label_cobi', 'add.hint_cobi', 'add.error.name_lego_only',
        'queue.set_number', 'queue.state.queued', 'queue.state.done', 'queue.files', 'queue.phase.lookup', 'queue.phase.files', 'queue.phase.storing',
        'add.searching', 'add.search_question', 'add.search_none', 'add.search_no_catalog', 'add.search_year', 'add.search_all_years',
        'manual.error.name', 'manual.error.brand_name', 'manual.error.exists', 'manual.error.failed', 'manual.saving',
        'count.set', 'count.sets', 'pwa.offline', 'pwa.updated',
        'other.dialog_title', 'other.kept', 'other.looking', 'other.found_pages', 'other.found_pdfs', 'other.none', 'other.unreachable',
        'other.look_failed', 'other.downloading', 'other.download_failed', 'other.enabled', 'other.enable_env', 'other.enable_failed', 'other.network',
    ];

    /** @var array<string, array<string, string>> */
    private array $catalogs = [];

    public function __construct(public readonly string $locale, private readonly string $dir = __DIR__ . '/i18n')
    {
    }

    /**
     * The active locale: ?lang=, then the lang cookie, then Accept-Language, then English.
     *
     * @return array{0: string, 1: bool} locale and whether to store it in the cookie
     */
    public static function resolve(array $get, array $cookie, string $acceptLanguage): array
    {
        $lang = $get['lang'] ?? null;
        if (is_string($lang) && isset(self::LOCALES[$lang])) {
            return [$lang, true];
        }
        $lang = $cookie['lang'] ?? null;
        if (is_string($lang) && isset(self::LOCALES[$lang])) {
            return [$lang, false];
        }
        return [self::negotiate($acceptLanguage), false];
    }

    /** The supported locale with the highest q in an Accept-Language header, by primary subtag. */
    public static function negotiate(string $header): string
    {
        $best = 'en';
        $bestQ = -1.0;
        foreach (explode(',', $header) as $part) {
            $bits = explode(';', trim($part));
            $primary = strtolower(explode('-', trim($bits[0]))[0]);
            $q = 1.0;
            foreach (array_slice($bits, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/', $param, $m)) {
                    $q = (float) $m[1];
                }
            }
            if (isset(self::LOCALES[$primary]) && $q > $bestQ) {
                $best = $primary;
                $bestQ = $q;
            }
        }
        return $best;
    }

    /** @return array<string, string> */
    public function catalog(string $locale): array
    {
        if (!isset($this->catalogs[$locale])) {
            $merged = [];
            foreach ($this->read($locale) as $strings) {
                $merged += $strings;
            }
            $this->catalogs[$locale] = $merged;
        }
        return $this->catalogs[$locale];
    }

    /**
     * Keys that more than one file of a language defines, with the files (the CI check, I18nTest).
     *
     * @return array<string, list<string>>
     */
    public function duplicates(string $locale): array
    {
        $seen = [];
        foreach ($this->read($locale) as $file => $strings) {
            foreach (array_keys($strings) as $key) {
                $seen[$key][] = $file;
            }
        }
        return array_filter($seen, fn (array $files): bool => count($files) > 1);
    }

    /** @return list<string> the area files of a language, e.g. core, sets, add */
    public function areas(string $locale): array
    {
        return array_map(fn (string $f): string => basename($f, '.json'), glob("{$this->dir}/$locale/*.json") ?: []);
    }

    /** @return array<string, array<string, string>> file name => strings, the single file first, then the areas by name */
    private function read(string $locale): array
    {
        $files = glob("{$this->dir}/$locale/*.json") ?: [];
        sort($files);
        if (is_file("{$this->dir}/$locale.json")) {
            array_unshift($files, "{$this->dir}/$locale.json");
        }
        $out = [];
        foreach ($files as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            $out[basename(dirname($file)) . '/' . basename($file)] = is_array($data) ? $data : [];
        }
        return $out;
    }

    /** Translates a key; %s and %d are filled from $args. Missing keys fall back to English, then the key. */
    public function t(string $key, array $args = []): string
    {
        $text = $this->catalog($this->locale)[$key] ?? $this->catalog('en')[$key] ?? $key;
        return $args === [] ? $text : vsprintf($text, $args);
    }

    /** @return array<string, string> */
    public function jsStrings(): array
    {
        $out = [];
        foreach (self::JS_KEYS as $key) {
            $out[$key] = $this->t($key);
        }
        return $out;
    }
}
