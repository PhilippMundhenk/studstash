<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The weekly check of the real sources (.github/workflows/source-check.yml): looks up reference
 * sets and checks what came back, so a changed page shows up as a red run before a user sees it.
 * A reference says what to expect: a name, a number of PDFs, page scans or pictures. The first PDF,
 * scan and picture are fetched in part and must start like the real thing.
 */
final class SourceCheck
{
    /** @param array<string, Source> $sources by name */
    public function __construct(private readonly array $sources, private readonly HttpClient $http)
    {
    }

    /**
     * A reference with "unavailable": true is something a source does not offer now (COBI's manuals,
     * #207): it never fails the run, and its note says whether it is still unavailable or back (all
     * its expectations met).
     *
     * @param list<array<string, mixed>> $references each with source, set and optionally label,
     *        name (default true), min_pdfs, min_scans, min_images, unavailable
     * @return list<array{source: string, set: string, label: string, ok: bool, problems: list<string>, note?: string}>
     */
    public function run(array $references): array
    {
        $results = [];
        foreach ($references as $ref) {
            $problems = $this->check($ref);
            if (($ref['unavailable'] ?? false) === true) {
                $results[] = [
                    'source' => (string) $ref['source'],
                    'set' => (string) $ref['set'],
                    'label' => (string) ($ref['label'] ?? ''),
                    'ok' => true,
                    'problems' => [],
                    'note' => $problems === [] ? 'available again' : 'expected unavailable (' . implode('; ', $problems) . ')',
                ];
                continue;
            }
            $results[] = [
                'source' => (string) $ref['source'],
                'set' => (string) $ref['set'],
                'label' => (string) ($ref['label'] ?? ''),
                'ok' => $problems === [],
                'problems' => $problems,
            ];
        }
        return $results;
    }

    /** @param array<string, mixed> $ref @return list<string> what is wrong, empty when all is well */
    private function check(array $ref): array
    {
        $source = $this->sources[(string) $ref['source']] ?? null;
        $id = SetId::parse((string) $ref['set']);
        if ($source === null || $id === null) {
            return ['the reference names an unknown source or an invalid set'];
        }
        try {
            $found = $source->lookup($id);
        } catch (SourceException $e) {
            return ['lookup failed: ' . $e->getMessage()];
        }
        $pdfs = array_values(array_filter($found->assets, fn (string $u): bool => (bool) preg_match('/\.pdf$/i', (string) parse_url($u, PHP_URL_PATH))));
        $problems = [];
        if (($ref['name'] ?? true) && ($found->name ?? '') === '') {
            $problems[] = 'no name found';
        }
        foreach (['pdfs' => $pdfs, 'scans' => $found->scans, 'images' => $found->pictures] as $kind => $urls) {
            $min = (int) ($ref["min_$kind"] ?? 0);
            if (count($urls) < $min) {
                $problems[] = count($urls) . " $kind found, at least $min expected";
            }
        }
        return array_merge(
            $problems,
            $this->probe('PDF', $pdfs[0] ?? null, ['%PDF']),
            $this->probe('scan', $found->scans[0] ?? null, ["\xFF\xD8"]),
            $this->probe('picture', $found->pictures[0] ?? null, ["\xFF\xD8", "\x89PNG", 'GIF8', 'RIFF']),
        );
    }

    /** @param list<string> $magics @return list<string> */
    private function probe(string $kind, ?string $url, array $magics): array
    {
        if ($url === null) {
            return [];
        }
        $answer = $this->http->peek($url);
        if ($answer['status'] !== 200 && $answer['status'] !== 206) {
            $why = $answer['error'] !== '' ? $answer['error'] : 'HTTP ' . $answer['status'];
            return ["first $kind $url: $why"];
        }
        foreach ($magics as $magic) {
            if (str_starts_with($answer['body'], $magic)) {
                return [];
            }
        }
        return ["first $kind $url is not a real file of its kind"];
    }

    /** @param list<array{source: string, set: string, label: string, ok: bool, problems: list<string>}> $results */
    public static function report(array $results): string
    {
        $text = '';
        foreach ($results as $r) {
            $text .= sprintf("%s  %s %s%s%s\n", $r['ok'] ? 'ok  ' : 'FAIL', $r['source'], $r['set'], $r['label'] !== '' ? " ({$r['label']})" : '', isset($r['note']) ? " — {$r['note']}" : '');
            foreach ($r['problems'] as $problem) {
                $text .= "      - $problem\n";
            }
        }
        return $text;
    }
}
