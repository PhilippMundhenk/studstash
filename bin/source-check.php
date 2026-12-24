<?php

// Checks the real sources with the reference sets (src/SourceCheck.php), for the weekly workflow:
//   php bin/source-check.php [--json results.json] [--record <data folder>] [references.json]
// --record writes <data folder>/source-check.txt, which the status page of the app shows (#36).
// Exit status 1 when a reference fails. The opt-in scan source is checked too; the check does not
// switch it on for anybody.

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Studstash\ArchiveOrgSource;
use Studstash\BrickInstructionsSource;
use Studstash\CobiShop;
use Studstash\CobiSource;
use Studstash\Config;
use Studstash\HttpClient;
use Studstash\LegoSource;
use Studstash\SourceCheck;
use Studstash\SourceCheckLog;

$args = array_slice($argv, 1);
$json = null;
if (($i = array_search('--json', $args, true)) !== false) {
    $json = (string) ($args[$i + 1] ?? '');
    array_splice($args, (int) $i, 2);
}
$record = null;
if (($i = array_search('--record', $args, true)) !== false) {
    $record = (string) ($args[$i + 1] ?? '');
    array_splice($args, (int) $i, 2);
}
$file = $args[0] ?? __DIR__ . '/../tools/source-check/references.json';
$references = json_decode((string) @file_get_contents($file), true)['references'] ?? null;
if (!is_array($references)) {
    fwrite(STDERR, "cannot read the references in $file\n");
    exit(2);
}
$defaults = Config::DEFAULTS;
$http = new HttpClient(30, 1, delayMs: 1000);
$sources = [
    'lego.com' => new LegoSource($http, $defaults['lego']['base_url'], $defaults['lego']['locale']),
    'archive.org' => new ArchiveOrgSource($http, $defaults['sources']['archive_org_base_url']),
    'brickinstructions.com' => new BrickInstructionsSource($http, $defaults['sources']['brickinstructions_base_url']),
    // the lists go into a temporary folder: the check keeps nothing (#62). Manuals are asked for too, so
    // the references marked "unavailable" notice when COBI offers them again (#207)
    'cobi.eu' => new CobiSource(
        $http,
        $tmp = sys_get_temp_dir() . '/studstash-source-check-' . getmypid(),
        $defaults['sources']['cobi_base_url'],
        $defaults['sources']['cobi_manuals_base_url'],
        null,
        new CobiShop($http, $tmp, $defaults['sources']['cobi_shop_url']),
        true,
    ),
];
$results = (new SourceCheck($sources, $http))->run($references);
echo SourceCheck::report($results);
if ($json !== null && $json !== '') {
    file_put_contents($json, json_encode(['results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
if ($record !== null && $record !== '') {
    SourceCheckLog::forDataDir(rtrim($record, '/'))->write($results);
}
exit(in_array(false, array_column($results, 'ok'), true) ? 1 : 0);
