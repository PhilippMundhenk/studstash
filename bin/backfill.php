<?php

// Fills in what existing sets are missing (src/Backfill.php): details from the catalog, pictures and
// instructions through the sources, "no instructions found" remembered. Resumable, one set at a
// time with a pause. Started in the background by start.sh and by api.php?action=backfill:
//   php bin/backfill.php [--auto] [--limit N] [data folder]
// --auto (start.sh) respects backfill.enabled in config.json; without it the run is asked for.

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Studstash\Backfill;
use Studstash\Catalog;
use Studstash\Config;
use Studstash\Elements;
use Studstash\Log;
use Studstash\LooseMinifigs;
use Studstash\PictureMigration;

set_time_limit(0);
$args = array_slice($argv, 1);
$auto = in_array('--auto', $args, true);
$limit = 0;
if (($i = array_search('--limit', $args, true)) !== false) {
    $limit = max(0, (int) ($args[$i + 1] ?? 0));
    array_splice($args, (int) $i, 2);
}
$args = array_values(array_filter($args, fn (string $a): bool => $a !== '--auto'));
$env = getenv();
if (($args[0] ?? '') !== '') {
    $env['STUDSTASH_DATA_DIR'] = $args[0];
}
$config = Config::load($env);
$log = new Log($config->logFile());
// element IDs in parts lists become part and colour (#134); cheap, so not tied to backfill.enabled
Elements::run($config->dataDir, new Catalog($config->dataDir), $log);
// figures saved with the old example number of the form field become the person's own figures (#143)
(new LooseMinifigs($config->dataDir, new Catalog($config->dataDir)))->clearPlaceholderNumbers();
// the pictures migration of #217 (shop links, booklet covers, the set picture instead of the box):
// once per set, on the first run after the update, whatever backfill.enabled says
PictureMigration::fromConfig($config, $log)->run();
if ($auto && !$config->get('backfill', 'enabled')) {
    $log->line('backfill', 'switched off (backfill.enabled in config.json), not started');
    exit(0);
}
Backfill::fromConfig($config, $log)->run($limit);
