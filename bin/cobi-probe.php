<?php

// Looks whether COBI's manuals are back online (src/CobiManualsProbe.php, #207): about once a month,
// a few requests one at a time. Never switches anything on.
//   php bin/cobi-probe.php [--force] [--json result.json] [data folder]
// start.sh runs it every hour (it only looks when the last look is a month old, and only while
// sources.cobi is on and sources.cobi_manuals is off); the monthly workflow runs it with --force and
// opens the issue "COBI manuals may be back" when it finds them.

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Studstash\CobiManualsProbe;
use Studstash\Config;
use Studstash\Log;

$args = array_slice($argv, 1);
$force = in_array('--force', $args, true);
$json = null;
if (($i = array_search('--json', $args, true)) !== false) {
    $json = (string) ($args[$i + 1] ?? '');
    array_splice($args, (int) $i, 2);
}
$args = array_values(array_filter($args, fn (string $a): bool => $a !== '--force'));
$env = getenv();
if (($args[0] ?? '') !== '') {
    $env['STUDSTASH_DATA_DIR'] = $args[0];
}
$config = Config::load($env);
if (!$force && ($config->get('sources', 'cobi') !== true || $config->get('sources', 'cobi_manuals') === true)) {
    exit(0);
}
$result = CobiManualsProbe::fromConfig($config, new Log($config->logFile()))->run($force);
if ($json !== null && $json !== '') {
    file_put_contents($json, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
