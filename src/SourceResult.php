<?php

declare(strict_types=1);

namespace Studstash;

/** What a source found for a set: its name, the page it came from and the files to download. */
final class SourceResult
{
    /**
     * @param list<string> $assets URLs of instructions, their thumbnails and pictures
     * @param ?string $source the source that found it ("lego.com"); null means the one that was asked
     * @param list<string> $pictures the URLs among $assets that are pictures (kept when another source brings the instructions)
     * @param list<string> $scans JPEG page scans of a booklet, in page order (made into one PDF)
     * @param int $delayMs pause between the downloads of $scans, out of politeness
     * @param list<string> $tried one line per source that did not deliver, "<source>: <why>"
     * @param array<string, string> $fileNames URL => file name, for files whose URL does not end in the right name (a booklet's cover is stored under the PDF's base name, #211)
     * @param list<string> $extras the URLs among $assets that are extra booklets (additional information, not building steps, #211)
     * @param list<string> $optional the URLs among $assets that may not exist (a booklet cover at its derived address, #217): a failure is logged, not counted
     */
    public function __construct(
        public readonly ?string $name,
        public readonly string $pageUrl,
        public readonly array $assets,
        public readonly ?string $source = null,
        public readonly array $pictures = [],
        public readonly array $scans = [],
        public readonly int $delayMs = 0,
        public readonly array $tried = [],
        public readonly array $fileNames = [],
        public readonly array $extras = [],
        public readonly array $optional = [],
    ) {
    }

    /** True when there is at least one PDF or booklet scan; pictures alone are not instructions. */
    public function hasInstructions(): bool
    {
        if ($this->scans !== []) {
            return true;
        }
        foreach ($this->assets as $url) {
            if (preg_match('/\.pdf$/i', (string) parse_url($url, PHP_URL_PATH))) {
                return true;
            }
        }
        return false;
    }
}
