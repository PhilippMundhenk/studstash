<?php

// Asks the sources again for sets without instructions (src/Recheck.php, #212): the sets that are
// due by their back-off, once the sets marked missing since the lego.com page change, and every
// set of a source that works again. Only queues them; the download queue does the lookups.
// Run by start.sh at start and every hour:
//   php bin/recheck.php [data folder]

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Studstash\Config;
use Studstash\Log;
use Studstash\Recheck;

$env = getenv();
if (($argv[1] ?? '') !== '') {
    $env['STUDSTASH_DATA_DIR'] = $argv[1];
}
$config = Config::load($env);
$log = new Log($config->logFile());
$r = Recheck::fromConfig($config, $log)->run();
if (!$r['enabled']) {
    exit(0);
}
$log->line('recheck', "{$r['sets']} sets without instructions, {$r['queued']} queued to be checked again"
    . ($r['recovered'] !== [] ? ' (' . implode(', ', $r['recovered']) . ' works again)' : ''));
