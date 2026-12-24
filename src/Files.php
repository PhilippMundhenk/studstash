<?php

declare(strict_types=1);

namespace Studstash;

/** Finds pictures and instructions among the files of a set folder. */
final class Files
{
    /** @return list<string> plain files in $dir, without hidden ones and Synology's @eaDir */
    public static function list(string $dir): array
    {
        $out = [];
        foreach (@scandir($dir) ?: [] as $entry) {
            if ($entry[0] !== '.' && $entry !== '@eaDir' && is_file($dir . '/' . $entry)) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /** The main picture: <number>_Prod*, *_Prod*, *Prod*, *WEB_PRI*, <number>_Box1*. */
    public static function mainImage(array $files, string $number): ?string
    {
        $images = array_values(array_filter($files, fn (string $f): bool => (bool) preg_match('/\.(png|jpe?g)$/i', $f)));
        $n = preg_quote($number, '/');
        $patterns = [
            '/^' . $n . '_Prod.*\.(png|jpe?g)$/i',
            '/_Prod.*\.(png|jpe?g)$/i',
            '/Prod.*\.(png|jpe?g)$/i',
            '/WEB_PRI.*\.(png|jpe?g)$/i',
            // lego.com's set picture since #211 is a box picture, sometimes with a LEGO_ prefix
            '/^(?:LEGO_)?' . $n . '_Box1.*\.(png|jpe?g)$/i',
        ];
        foreach ($patterns as $p) {
            foreach ($images as $img) {
                if (preg_match($p, $img)) {
                    return $img;
                }
            }
        }
        return null;
    }

    /** @return list<string> the PDFs, sorted naturally (6308552 < 6308553 < 6309236) */
    public static function pdfs(array $files): array
    {
        $pdfs = array_values(array_filter($files, fn (string $f): bool => (bool) preg_match('/\.pdf$/i', $f)));
        usort($pdfs, 'strnatcmp');
        return $pdfs;
    }

    /** The thumbnail of a PDF: a picture with the same base name. */
    public static function thumb(array $files, string $pdf): ?string
    {
        $base = (string) preg_replace('/\.pdf$/i', '', $pdf);
        foreach (['.png', '.jpg', '.jpeg'] as $ext) {
            if (in_array($base . $ext, $files, true)) {
                return $base . $ext;
            }
        }
        return null;
    }

    /** Deletes a folder and everything in it, without following symbolic links. */
    public static function removeTree(string $dir): bool
    {
        if (is_link($dir) || !is_dir($dir)) {
            return @unlink($dir);
        }
        foreach (@scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($dir . '/' . $entry);
            }
        }
        return @rmdir($dir);
    }
}
