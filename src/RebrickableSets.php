<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The variants in Rebrickable's sets.csv (docs/adr/0001-storage.md, "Catalog dumps"): columns
 * set_num, name, year, theme_id, num_parts, img_url, set_num being "<number>-<variant>". The file is
 * read line by line, so a lookup never holds the 20,000 sets in memory; without the file the
 * catalog knows nothing and every question is answered "unknown".
 */
final class RebrickableSets implements VariantCatalog
{
    public function __construct(private readonly string $file)
    {
    }

    /** True when the catalog file is there (a set it does not list is then really unknown to it). */
    public function installed(): bool
    {
        return is_file($this->file);
    }

    public function variants(string $baseNumber): array
    {
        $handle = preg_match('/^[0-9]{1,8}$/', $baseNumber) ? @fopen($this->file, 'rb') : false;
        if ($handle === false) {
            return [];
        }
        $columns = null;
        $found = [];
        $prefix = $baseNumber . '-';
        while (($line = fgets($handle)) !== false) {
            if ($columns === null) {
                $columns = array_flip(str_getcsv(trim($line, "\r\n\xEF\xBB\xBF"), escape: ''));
                continue;
            }
            if (!str_starts_with($line, $prefix) && !str_starts_with($line, '"' . $prefix)) {
                continue;
            }
            $row = str_getcsv(rtrim($line, "\r\n"), escape: '');
            $candidate = $this->candidate($row, $columns);
            if ($candidate !== null && $candidate->id->baseNumber() === $baseNumber) {
                $found[] = $candidate;
            }
        }
        fclose($handle);
        usort($found, fn (SetCandidate $a, SetCandidate $b): int => strnatcmp($a->id->number, $b->id->number));
        return $found;
    }

    public function find(SetId $id): ?SetCandidate
    {
        $all = $this->variants($id->baseNumber());
        if ($id->variant() === null) {
            return count($all) === 1 ? $all[0] : null;
        }
        foreach ($all as $candidate) {
            if ($candidate->id->number === $id->number) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * @param list<?string> $row
     * @param array<int|string, int> $columns column name => position
     */
    private function candidate(array $row, array $columns): ?SetCandidate
    {
        $get = fn (string $name): string => trim((string) ($row[$columns[$name] ?? -1] ?? ''));
        $id = SetId::parse($get('set_num'));
        $name = Meta::clean($get('name'));
        if ($id === null || $id->variant() === null || $name === '') {
            return null;
        }
        $image = $get('img_url');
        return new SetCandidate(
            $id,
            $name,
            ctype_digit($get('year')) ? (int) $get('year') : null,
            ctype_digit($get('num_parts')) ? (int) $get('num_parts') : null,
            preg_match('#^https?://\S+$#', $image) ? $image : null,
        );
    }
}
