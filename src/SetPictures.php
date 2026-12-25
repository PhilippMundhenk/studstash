<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The pictures of a set (#217): which one is the main picture, what kind each is, the gallery of the
 * set page, a main picture chosen by hand and pictures added by hand.
 *
 * set.txt keys (docs/adr/0001-storage.md):
 *
 *     image: <file>            the main picture
 *     image_source: <source>   where it came from: rebrickable, lego.com, lego.com box, by hand, …
 *     image_url: <url>         the address it was fetched from
 *     image_chosen: <date>     chosen by hand on the set page: nothing automatic changes it again
 *     added_picture: <file>    one line per picture added by hand
 *     shop_url: <url>          the set's LEGO shop page, opened in the person's browser
 *
 * The preferred main picture is a picture of the built set: the Rebrickable catalog's set picture,
 * then a set picture from lego.com, and only then the box picture.
 */
final class SetPictures
{
    /** The file the catalog's (Rebrickable's) set picture is stored under. */
    public const CATALOG = 'catalog-image';
    public const REBRICKABLE = 'rebrickable';
    public const BY_HAND = 'by hand';
    public const BOX = 'lego.com box';
    /** Largest picture added by hand, in pixels (like the thumbnails, memory). */
    private const MAX_PIXELS = 60_000_000;

    /** True when a file name or URL looks like a box picture: "box" in it, any case (71829_Box1_v29.png). */
    public static function isBoxName(string $nameOrUrl): bool
    {
        $name = basename((string) (parse_url($nameOrUrl, PHP_URL_PATH) ?? $nameOrUrl));
        return stripos($name, 'box') !== false;
    }

    /** True for a picture of the built set by its name: the catalog's, or lego.com's *_Prod* and *WEB_PRI*. */
    public static function isSetPhotoName(string $name): bool
    {
        return (bool) preg_match('/^' . self::CATALOG . '\.\w+$|Prod|WEB_PRI/i', $name) && !self::isBoxName($name);
    }

    /** The file name the catalog's set picture at $url is stored under: catalog-image.jpg or .png. */
    public static function catalogFile(string $url): string
    {
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        return self::CATALOG . '.' . (in_array($ext, ['jpg', 'jpeg', 'png'], true) ? $ext : 'jpg');
    }

    /**
     * Gives a picture the extension of its real type (Rebrickable's 71829-1.jpg is a transparent PNG):
     * catalog-image.jpg becomes catalog-image.png. Returns the file name afterwards.
     */
    public static function realExtension(string $dir, string $file): string
    {
        $info = @getimagesize("$dir/$file");
        $ext = $info === false ? null : match ($info[2]) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            default => null,
        };
        $current = strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'jpeg' ? 'jpg' : strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($ext === null || $ext === $current) {
            return $file;
        }
        $renamed = pathinfo($file, PATHINFO_FILENAME) . ".$ext";
        return @rename("$dir/$file", "$dir/$renamed") ? $renamed : $file;
    }

    /** @return list<string> the pictures among $files: JPEG and PNG */
    public static function images(array $files): array
    {
        return array_values(array_filter($files, fn (string $f): bool => (bool) preg_match('/\.(png|jpe?g)$/i', $f)));
    }

    /**
     * What the main picture of a set is, for the migration (#217):
     * none, chosen (by hand), hand (added by hand or the cover of a set added by hand), set (a
     * picture of the built set), box (a box picture) or unknown (a name that says nothing: may be a box).
     *
     * @param list<string> $files
     * @return array{kind: string, file: ?string, why: string}
     */
    public static function classify(Meta $meta, array $files, string $number): array
    {
        $file = $meta->get('image');
        if ($file === null || !in_array($file, $files, true)) {
            $file = Files::mainImage($files, $number);
        }
        if ($file === null) {
            return ['kind' => 'none', 'file' => null, 'why' => 'no picture'];
        }
        $source = (string) $meta->get('image_source');
        $url = (string) $meta->get('image_url');
        return match (true) {
            $meta->has('image_chosen') => ['kind' => 'chosen', 'file' => $file, 'why' => 'chosen by hand on ' . $meta->get('image_chosen')],
            $source === self::BY_HAND || in_array($file, $meta->all('added_picture'), true) || ($meta->get('source') === 'manual' && preg_match('/^cover\.\w+$/', $file)) => ['kind' => 'hand', 'file' => $file, 'why' => 'added by hand'],
            $source === self::BOX => ['kind' => 'box', 'file' => $file, 'why' => 'recorded as a box picture'],
            self::isBoxName($file) => ['kind' => 'box', 'file' => $file, 'why' => "the name contains 'box'"],
            $url !== '' && self::isBoxName($url) => ['kind' => 'box', 'file' => $file, 'why' => "its address contains 'box'"],
            $source === self::REBRICKABLE || self::isSetPhotoName($file) => ['kind' => 'set', 'file' => $file, 'why' => 'a picture of the built set'],
            default => ['kind' => 'unknown', 'file' => $file, 'why' => 'the name does not say what it shows, may be a box picture'],
        };
    }

    /**
     * The pictures of the set page's gallery: every picture in the folder except booklet covers and
     * scanned pages, the main picture first.
     *
     * @param list<string> $files
     * @return list<string>
     */
    public static function gallery(array $files, ?string $main): array
    {
        $covers = [];
        foreach (Files::pdfs($files) as $pdf) {
            $covers[] = Files::thumb($files, $pdf);
        }
        $out = array_values(array_filter(self::images($files), fn (string $f): bool => !in_array($f, $covers, true) && !preg_match('/^scan-\d+\.jpg$/', $f)));
        usort($out, fn (string $a, string $b): int => [$a !== $main, $a] <=> [$b !== $main, $b]);
        return $out;
    }

    /**
     * Makes one of the set's pictures the main picture, by hand: set.txt gets image_chosen, so
     * neither a download nor the migration changes it again.
     *
     * @return ?string an error, null when done
     */
    public static function choose(Library $library, string $rawId, string $file): ?string
    {
        $id = SetId::parse($rawId);
        $dir = $id === null ? null : $library->dirOf($id);
        if ($dir === null) {
            return $id === null ? 'Invalid set id: ' . trim($rawId) : 'Set not found';
        }
        if (!in_array($file, self::gallery(Files::list($dir), null), true)) {
            return 'Not a picture of this set';
        }
        return $library->change($rawId, function (Meta $meta) use ($file): void {
            $meta->set('image', $file);
            $meta->set('image_chosen', gmdate('Y-m-d'));
        });
    }

    /**
     * Pictures added by hand (#217): uploaded, dropped or pasted JPEG and PNG files. They join the
     * gallery as added-<date>-<n>.<ext>; the first becomes the main picture when the set has none.
     *
     * @param list<array{path: string, name: string}> $uploads
     * @return array{ok: bool, error: ?string, added: list<string>}
     */
    public static function add(Library $library, string $rawId, array $uploads, int $maxBytes): array
    {
        $id = SetId::parse($rawId);
        $dir = $id === null ? null : $library->dirOf($id);
        if ($dir === null) {
            return ['ok' => false, 'error' => $id === null ? 'Invalid set id: ' . trim($rawId) : 'Set not found', 'added' => []];
        }
        if ($uploads === []) {
            return ['ok' => false, 'error' => 'No picture given', 'added' => []];
        }
        $checked = [];
        foreach ($uploads as $upload) {
            $name = Meta::clean($upload['name']) ?: 'picture';
            $size = (int) @filesize($upload['path']);
            if ($size < 1 || $size > $maxBytes) {
                return ['ok' => false, 'error' => $size < 1 ? "$name is empty" : "$name is larger than " . intdiv($maxBytes, 1048576) . ' MB', 'added' => []];
            }
            $info = @getimagesize($upload['path']);
            if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                return ['ok' => false, 'error' => "$name is not a JPEG or PNG picture", 'added' => []];
            }
            if ($info[0] * $info[1] > self::MAX_PIXELS) {
                return ['ok' => false, 'error' => "$name has too many pixels", 'added' => []];
            }
            $checked[] = [$upload['path'], $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg'];
        }
        $files = Files::list($dir);
        $added = [];
        $stamp = gmdate('Ymd-His');
        $n = 1;
        foreach ($checked as [$path, $ext]) {
            while (in_array($target = "added-$stamp-$n.$ext", $files, true)) {
                $n++;
            }
            if (!@copy($path, "$dir/$target")) {
                return ['ok' => false, 'error' => "Could not write $target", 'added' => $added];
            }
            $files[] = $target;
            $added[] = $target;
            $n++;
        }
        $error = $library->change($rawId, function (Meta $meta) use ($added, $files, $id): void {
            $meta->setAll('added_picture', array_values(array_unique([...$meta->all('added_picture'), ...$added])));
            $current = $meta->get('image');
            if (($current === null || !in_array($current, $files, true)) && Files::mainImage($files, $id->baseNumber()) === null) {
                $meta->set('image', $added[0]);
                $meta->set('image_source', self::BY_HAND);
            }
        });
        return ['ok' => $error === null, 'error' => $error, 'added' => $added];
    }

    /**
     * The address of the set's LEGO shop page, replaced by hand (#217): only http(s) addresses on
     * lego.com; an empty value brings back the default one.
     *
     * @return array{ok: bool, error: ?string, url: ?string}
     */
    public static function setShopUrl(Library $library, string $rawId, string $url, string $locale): array
    {
        $id = SetId::parse($rawId);
        if ($id === null || $id->brand !== 'lego') {
            return ['ok' => false, 'error' => 'Only LEGO sets have a LEGO shop page', 'url' => null];
        }
        $url = trim($url);
        if ($url === '') {
            $url = LegoSource::shopUrl($id, $locale);
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (strlen($url) > 500 || !preg_match('#^https?://[^\s"<>]+$#i', $url) || !($host === 'lego.com' || str_ends_with($host, '.lego.com'))) {
            return ['ok' => false, 'error' => 'The address must be a page on lego.com', 'url' => null];
        }
        $error = $library->change($rawId, fn (Meta $meta) => $meta->set('shop_url', $url));
        return ['ok' => $error === null, 'error' => $error, 'url' => $error === null ? $url : null];
    }
}
