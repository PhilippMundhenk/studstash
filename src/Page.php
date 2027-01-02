<?php

declare(strict_types=1);

namespace Studstash;

/**
 * Renders pages: a page template from src/templates/ inside the shared chrome of
 * src/templates/layout.php (head, brand bar with navigation and menu, footer, toasts).
 *
 * A new page is a public/<page>.php that calls Page::render() with its template, its entry in
 * NAV and its scripts; docs/DEVELOPMENT.md ("Adding a page") has the steps.
 */
final class Page
{
    /**
     * The navigation in the brand bar, in this order: id (the `active` argument of render()),
     * link and the i18n key of the label. Add an entry here for a new page.
     */
    public const NAV = [
        // group: the section in the drawer (#125); top: also in the bar on wide screens;
        // advanced: only in advanced mode (simple mode shows what children need)
        ['id' => 'sets', 'href' => './', 'label' => 'nav.sets', 'group' => 'collection', 'top' => true, 'advanced' => false],
        ['id' => 'tags', 'href' => 'tags.php', 'label' => 'nav.tags', 'group' => 'collection', 'top' => true, 'advanced' => false],
        ['id' => 'wishlist', 'href' => 'wishlist.php', 'label' => 'footer.wishlist', 'group' => 'collection', 'top' => true, 'advanced' => false],
        ['id' => 'stats', 'href' => 'stats.php', 'label' => 'footer.stats', 'group' => 'collection', 'top' => true, 'advanced' => false],
        ['id' => 'parts', 'href' => 'parts.php', 'label' => 'nav.parts', 'group' => 'parts', 'top' => true, 'advanced' => false],
        ['id' => 'loose', 'href' => 'loose.php', 'label' => 'nav.loose', 'group' => 'parts', 'top' => true, 'advanced' => true],
        ['id' => 'catalog', 'href' => 'catalog.php', 'label' => 'nav.catalog', 'group' => 'parts', 'top' => true, 'advanced' => true],
        ['id' => 'import', 'href' => 'import.php', 'label' => 'footer.import', 'group' => 'manage', 'top' => false, 'advanced' => true],
        ['id' => 'backup', 'href' => 'backup.php', 'label' => 'footer.backup', 'group' => 'manage', 'top' => false, 'advanced' => true],
        ['id' => 'status', 'href' => 'status.php', 'label' => 'footer.status', 'group' => 'manage', 'top' => false, 'advanced' => true],
        ['id' => 'settings', 'href' => 'settings.php', 'label' => 'settings.title', 'group' => 'manage', 'top' => false, 'advanced' => true],
    ];

    /** The sections of the drawer, in this order. */
    public const NAV_GROUPS = ['collection', 'parts', 'manage'];

    /**
     * The version of the app for the service worker (#33): the newest change time of the scripts,
     * styles and the worker itself. A new release changes it, which makes browsers install a new
     * worker and drop what the old one saved.
     */
    public static function appVersion(): string
    {
        static $version = null;
        if ($version === null) {
            $root = dirname(__DIR__) . '/public';
            $files = array_merge(glob("$root/js/*.js") ?: [], glob("$root/css/*.css") ?: [], ["$root/sw.js", "$root/manifest.webmanifest", "$root/offline.html"]);
            $version = (string) max(1, ...array_map(fn (string $f): int => (int) @filemtime($f), $files));
        }
        return $version;
    }

    /** Theme choices of the switch; "system" follows prefers-color-scheme. */
    public const THEMES = ['system', 'light', 'dark'];

    /** How brands are written on the card badge (docs/BRANDING.md: as their owners write them). */
    public const BRAND_LABELS = [
        'lego' => 'LEGO',
        'nanoblock' => 'Nanoblock',
        'blocki' => 'Blocki',
        'cobi' => 'COBI',
        'mouldking' => 'Mould King',
        'custom' => 'Custom',
    ];

    /** @param array<string, string> $cookie */
    /** @param array<string, bool> $sources source name => enabled (SourceChain::enabled), for the choice in advanced mode (#52) */
    public static function index(Library $library, I18n $i18n, array $cookie, string $assetVersion, ?Mode $mode = null, array $sources = [], array $query = []): string
    {
        $mode ??= new Mode('');
        $advanced = $mode->advanced($cookie);
        $all = $library->list();
        // sold sets are hidden unless the show_sold cookie says otherwise (advanced mode only);
        // rendering that here avoids a flash of sold cards before the script runs
        $showSold = $advanced && ($cookie['show_sold'] ?? '') === '1';
        $nSold = count(array_filter($all, fn (array $s): bool => $s['sold']));
        $sort = self::sortOf($query, $cookie, $advanced);
        $matching = self::ordered(self::filterSets($all, $query, $showSold), $sort);
        // a page of cards (#124); ?show=N is the no-script "Show more": the first N cards
        $size = max(self::SETS_PAGE, min(5000, (int) ($query['show'] ?? 0)));
        $sets = array_slice($matching, 0, $size);
        $next = count($matching) > $size ? $size : null;
        return self::render('index', [
            'sets' => $sets,
            'allSets' => $all,
            'next' => $next,
            'sort' => $sort,
            'sorts' => SetOrder::SORTS,
            'moreUrl' => '?' . http_build_query(['show' => $size + self::SETS_PAGE] + array_intersect_key($query, array_flip(['q', 'brand', 'tag', 'sort']))),
            'diag' => $all === [] ? $library->diagnose() : null,
            'showSold' => $showSold,
            'nSold' => $nSold,
            'nVisible' => count($matching),
            'sources' => array_keys(array_filter($sources)),
            'offered' => SourceChain::offered($sources),
            // every brand for adding by hand, and the brands of the sets for the filter (#61)
            'brands' => (new Brands($library->dataDir))->all(),
            'setBrands' => array_unique(array_column($all, 'brand_name', 'brand')),
            'tagGroups' => (new Tags($library))->groups(),
        ], $i18n, $cookie, $assetVersion, 'sets', ['js/other-sources.js', 'js/app.js'], null, $mode);
    }

    /** The order of the collection page (#151): the choice of advanced mode (?sort=, else the cookie), else the set number. */
    public static function sortOf(array $query, array $cookie, bool $advanced): string
    {
        $sort = $query['sort'] ?? $cookie['sets_sort'] ?? '';
        return $advanced && is_string($sort) && in_array($sort, SetOrder::SORTS, true) ? $sort : 'number';
    }

    /** @param list<array<string, mixed>> $sets the sets in the order of Library::list() */
    private static function ordered(array $sets, string $sort): array
    {
        return $sort === 'number' ? $sets : SetOrder::sort($sets, $sort);
    }

    /** Sets shown on the collection page at once, and added with every further page (#124). */
    public const SETS_PAGE = 24;
    /** Cards of the first screenful: their pictures are fetched at once, the others when they come near. */
    public const EAGER_CARDS = 8;

    /**
     * The sets of the filters: q (number and title words), brand, tag (group=value) and sold sets.
     *
     * @param list<array<string, mixed>> $sets
     * @param array<string, mixed> $query
     * @return list<array<string, mixed>>
     */
    public static function filterSets(array $sets, array $query, bool $showSold): array
    {
        $words = TextMatch::words(is_string($query['q'] ?? null) ? $query['q'] : '');
        $brand = is_string($query['brand'] ?? null) ? $query['brand'] : '';
        $tag = is_string($query['tag'] ?? null) ? $query['tag'] : '';
        return array_values(array_filter($sets, function (array $s) use ($words, $brand, $tag, $showSold): bool {
            $tags = array_map(fn ($g, $v) => "$g=$v", array_keys($s['tags']), $s['tags']);
            return ($showSold || !$s['sold'])
                && TextMatch::matchesWords(TextMatch::normalize($s['number'] . ' ' . $s['title']), $words)
                && ($brand === '' || $s['brand'] === $brand)
                && ($tag === '' || in_array($tag, $tags, true));
        }));
    }

    /**
     * The next cards of the collection page for the infinite scrolling (#124): the HTML of the cards
     * from ?offset=, the offset of the one after (null on the last page) and the number of matches.
     *
     * @param array<string, mixed> $query q, brand, tag, offset
     * @param array<string, bool> $sources source name => enabled, for the offer of switched-off sources (#225)
     * @return array{html: string, next: ?int, count: int, sold: int}
     */
    public static function setCards(Library $library, I18n $i18n, array $cookie, ?Mode $mode, array $query, array $sources = []): array
    {
        $mode ??= new Mode('');
        $advanced = $mode->advanced($cookie);
        $all = $library->list();
        $matching = self::ordered(self::filterSets($all, $query, $advanced && ($cookie['show_sold'] ?? '') === '1'), self::sortOf($query, $cookie, $advanced));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = static fn (string $key, array $args = []): string => $e($i18n->t($key, $args));
        $tagGroups = (new Tags($library))->groups();
        $html = '';
        foreach (array_slice($matching, $offset, self::SETS_PAGE) as $i => $set) {
            $html .= self::include(__DIR__ . '/templates/set-card.php', ['set' => $set, 'eager' => $offset === 0 && $i < self::EAGER_CARDS, 'tagGroups' => $tagGroups, 'advanced' => $advanced, 'offered' => SourceChain::offered($sources), 'e' => $e, 't' => $t]);
        }
        $end = $offset + self::SETS_PAGE;
        return ['html' => $html, 'next' => count($matching) > $end ? $end : null, 'count' => count($matching), 'sold' => count(array_filter($all, fn (array $s): bool => $s['sold']))];
    }

    /**
     * A page: templates/<template>.php inside templates/layout.php.
     *
     * @param array<string, mixed> $vars variables for the page template
     * @param array<string, string> $cookie
     * @param list<string> $scripts page scripts after js/chrome.js, relative to public/
     * @param ?Mode $mode simple/advanced mode (#14); the page template gets $advanced
     * @param bool $bare a page without the brand bar, menu and footer (and without chrome.js), for the full-screen viewer
     */
    public static function render(string $template, array $vars, I18n $i18n, array $cookie, string $assetVersion, string $active, array $scripts = [], ?string $title = null, ?Mode $mode = null, bool $bare = false): string
    {
        $mode ??= new Mode('');
        $advanced = $mode->advanced($cookie);
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = static fn (string $key, array $args = []): string => $e($i18n->t($key, $args));
        $content = self::include(__DIR__ . "/templates/$template.php", $vars + ['i18n' => $i18n, 'e' => $e, 't' => $t, 'advanced' => $advanced]);
        return self::include(__DIR__ . '/templates/layout.php', [
            'content' => $content,
            'i18n' => $i18n,
            'e' => $e,
            't' => $t,
            'theme' => self::theme($cookie),
            'active' => $active,
            'nav' => self::NAV,
            'scripts' => array_merge(['js/pwa.js'], $bare ? [] : ['js/chrome.js', 'js/match.js', 'js/lists.js'], $scripts),
            'bare' => $bare,
            'appVersion' => self::appVersion(),
            'assetVersion' => $assetVersion,
            'title' => $title,
            'advanced' => $advanced,
            'hasPin' => $mode->hasPin(),
        ]);
    }

    /** The theme from the cookie: system, light or dark. */
    public static function theme(array $cookie): string
    {
        $theme = $cookie['theme'] ?? '';
        return in_array($theme, self::THEMES, true) ? $theme : 'system';
    }

    /**
     * A stored time stamp (2026-12-08T01:31:30Z) as people read it (2026-12-08 01:31), docs/UX.md
     * rule 6 (#157); anything else unchanged.
     */
    public static function when(string $stamp): string
    {
        return preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/', $stamp, $m) === 1 ? "$m[1] $m[2]" : $stamp;
    }

    public static function brandLabel(string $brand): string
    {
        return self::BRAND_LABELS[$brand] ?? ucfirst($brand);
    }

    /** @param array<string, mixed> $vars */
    private static function include(string $file, array $vars): string
    {
        extract($vars);
        ob_start();
        include $file;
        return (string) ob_get_clean();
    }
}
