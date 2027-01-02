<?php

declare(strict_types=1);

namespace Studstash;

/**
 * archive.org: users have uploaded LEGO instruction PDFs there (collection "legomanuals" and single
 * items). The public advanced search finds an item whose title names the set, the metadata API
 * lists its files, and the PDFs are fetched from /download/. No key; the requests are few and go
 * through the client's rate limit. Details and caveats in docs/SOURCES.md.
 */
final class ArchiveOrgSource implements Source
{
    /** An item with more PDFs than this is probably a whole collection, not one set. */
    public const MAX_FILES = 8;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $baseUrl = 'https://archive.org',
    ) {
    }

    public function name(): string
    {
        return 'archive.org';
    }

    public function lookup(SetId $id): SourceResult
    {
        if ($id->brand !== 'lego') {
            throw new SourceException('archive.org is only searched for LEGO sets');
        }
        $number = $id->baseNumber();
        $doc = self::pickItem($this->search($number), $number);
        if ($doc === null) {
            throw new SourceException("no item with $number and LEGO in its title", SourceException::UNKNOWN);
        }
        $files = $this->pdfFiles($doc['identifier']);
        if ($files === []) {
            throw new SourceException("item {$doc['identifier']} has no PDF", SourceException::UNKNOWN);
        }
        $item = rawurlencode($doc['identifier']);
        $assets = array_map(
            fn (string $file): string => "{$this->baseUrl}/download/$item/" . implode('/', array_map('rawurlencode', explode('/', $file))),
            $files,
        );
        $title = Meta::clean($doc['title']);
        return new SourceResult($title !== '' ? $title : null, "{$this->baseUrl}/details/$item", $assets, $this->name());
    }

    /** @return list<array{identifier: string, title: string}> */
    private function search(string $number): array
    {
        $query = rawurlencode("title:($number) AND title:lego");
        $url = "{$this->baseUrl}/advancedsearch.php?q=$query&fl%5B%5D=identifier&fl%5B%5D=title&rows=10&output=json";
        $json = $this->json($url, 'search');
        $docs = is_array($json['response']['docs'] ?? null) ? $json['response']['docs'] : [];
        $out = [];
        foreach ($docs as $doc) {
            if (is_array($doc) && is_string($doc['identifier'] ?? null)) {
                $out[] = ['identifier' => $doc['identifier'], 'title' => is_string($doc['title'] ?? null) ? $doc['title'] : ''];
            }
        }
        return $out;
    }

    /**
     * The first hit whose title has the set number as a whole number (not 60801 for 6080), says
     * LEGO and whose identifier is safe to put in a URL.
     *
     * @param list<array{identifier: string, title: string}> $docs
     * @return ?array{identifier: string, title: string}
     */
    public static function pickItem(array $docs, string $number): ?array
    {
        foreach ($docs as $doc) {
            $hasNumber = preg_match('/(?<![0-9])' . preg_quote($number, '/') . '(?![0-9])/', $doc['title']);
            if ($hasNumber && stripos($doc['title'], 'lego') !== false && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $doc['identifier'])) {
                return $doc;
            }
        }
        return null;
    }

    /** @return list<string> file names of the item's PDFs, the uploaded originals when they are marked */
    private function pdfFiles(string $identifier): array
    {
        $json = $this->json("{$this->baseUrl}/metadata/" . rawurlencode($identifier), 'metadata');
        $all = [];
        $originals = [];
        foreach (is_array($json['files'] ?? null) ? $json['files'] : [] as $file) {
            $name = is_array($file) && is_string($file['name'] ?? null) ? $file['name'] : '';
            if (!preg_match('/\.pdf$/i', $name) || str_contains($name, '..')) {
                continue;
            }
            $all[] = $name;
            if (($file['source'] ?? '') === 'original') {
                $originals[] = $name;
            }
        }
        return array_slice($originals ?: $all, 0, self::MAX_FILES);
    }

    /** @return array<string, mixed> */
    private function json(string $url, string $what): array
    {
        $response = $this->http->get($url);
        if ($response['status'] !== 200) {
            $why = $response['error'] !== '' ? $response['error'] : 'HTTP ' . $response['status'];
            throw new SourceException("$what request failed ($why)");
        }
        $json = json_decode($response['body'], true);
        if (!is_array($json)) {
            throw new SourceException("$what answer is not JSON");
        }
        return $json;
    }
}
