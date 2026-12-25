<?php

declare(strict_types=1);

namespace Studstash;

/**
 * Small copies of a set's pictures (#124): the product picture and the booklet covers are often
 * several MB, a card needs a few tens of KB. They sit in <set folder>/thumbs/<name>.<width>.jpg, are
 * made when a set is saved and by the backfill for sets that exist already, and are served as static
 * files (lighttpd gives them a long cache time). The original stays untouched; without the GD
 * extension nothing is made and the pages use the originals.
 */
final class Thumbnails
{
    public const DIR = 'thumbs';
    /** widths of the product picture on a card: 1x and 2x */
    public const PICTURE = [400, 800];
    /** widths of a booklet cover: 1x and 2x */
    public const COVER = [200, 400];
    /** pictures with more pixels than this are not opened (memory) */
    private const MAX_PIXELS = 60_000_000;

    /** Makes the missing copies of the pictures of a set folder; returns how many were made. */
    public static function forSet(string $dir, ?Meta $meta = null, ?string $number = null): int
    {
        if (!function_exists('imagecreatetruecolor') || !is_dir($dir)) {
            return 0;
        }
        $files = Files::list($dir);
        $made = 0;
        $main = $meta?->get('image');
        if ($main === null || !in_array($main, $files, true)) {
            $main = Files::mainImage($files, $number ?? '');
        }
        if ($main !== null) {
            $made += self::make($dir, $main, self::PICTURE);
        }
        foreach (Files::pdfs($files) as $pdf) {
            $cover = Files::thumb($files, $pdf);
            if ($cover !== null) {
                $made += self::make($dir, $cover, self::COVER);
            }
        }
        // the other pictures of the set page's gallery (#217)
        foreach (SetPictures::gallery($files, $main) as $picture) {
            if ($picture !== $main) {
                $made += self::make($dir, $picture, self::COVER);
            }
        }
        return $made;
    }

    /** @param list<int> $widths @return int copies made */
    public static function make(string $dir, string $name, array $widths): int
    {
        $source = "$dir/$name";
        $info = is_file($source) ? @getimagesize($source) : false;
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return 0;
        }
        $mtime = (int) @filemtime($source);
        $todo = array_filter($widths, fn (int $w): bool => !is_file(self::path($dir, $name, $w)) || (int) @filemtime(self::path($dir, $name, $w)) < $mtime);
        if ($todo === [] || (!is_dir("$dir/" . self::DIR) && !@mkdir("$dir/" . self::DIR, 0775) && !is_dir("$dir/" . self::DIR))) {
            return 0;
        }
        $image = $info[2] === IMAGETYPE_PNG ? @imagecreatefrompng($source) : @imagecreatefromjpeg($source);
        if ($image === false) {
            return 0;
        }
        $made = 0;
        foreach ($todo as $width) {
            // never enlarged: a small picture is copied at its own size
            $w = min($width, $info[0]);
            $h = max(1, (int) round($info[1] * $w / $info[0]));
            $copy = imagecreatetruecolor($w, $h);
            // transparent PNGs go on white, the plate they sit on
            imagefill($copy, 0, 0, (int) imagecolorallocate($copy, 255, 255, 255));
            imagecopyresampled($copy, $image, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
            $target = self::path($dir, $name, $width);
            $part = $target . '.tmp' . getmypid();
            if (@imagejpeg($copy, $part, 80) && @rename($part, $target)) {
                $made++;
            } else {
                @unlink($part);
            }
        }
        return $made;
    }

    public static function path(string $dir, string $name, int $width): string
    {
        return "$dir/" . self::DIR . "/$name.$width.jpg";
    }

    /**
     * The URLs of the copies of one picture for a 1x/2x srcset, or null when they were not made.
     *
     * @param list<int> $widths
     * @return ?array{src: string, srcset: string}
     */
    public static function urls(string $dir, string $base, string $name, array $widths): ?array
    {
        $parts = [];
        foreach ($widths as $width) {
            $path = self::path($dir, $name, $width);
            if (!is_file($path)) {
                return null;
            }
            $parts[$width] = $base . '/' . self::DIR . '/' . rawurlencode("$name.$width.jpg") . '?v=' . (int) @filemtime($path);
        }
        $first = array_key_first($parts);
        $srcset = [];
        foreach (array_values($parts) as $i => $url) {
            $srcset[] = $url . ' ' . ($i + 1) . 'x';
        }
        return ['src' => $parts[$first], 'srcset' => implode(', ', $srcset)];
    }
}
