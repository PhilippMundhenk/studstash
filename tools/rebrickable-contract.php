<?php

// The weekly contract check of Rebrickable's API (#144, #194): do the part lookups of the app still
// answer in the shape RebrickableApi reads? Two calls: one batched `lego/parts/?part_nums=` lookup and one
// with a wrong key (401). No MOC endpoint is ever called: Rebrickable's terms forbid automating MOC data.
// Uses the key in STUDSTASH_REBRICKABLE_API_KEY (the repository secret REBRICKABLE_API_KEY in
// .github/workflows/rebrickable-contract.yml) and never prints it. Writes results in the format of
// bin/source-check.php, so tools/source-check-report.sh opens or closes "Source check failing: Rebrickable API" (#211).
//   php tools/rebrickable-contract.php --json results.json [base url]
// Exit 0 when every check passed, 1 when one failed, 2 without a key.

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Studstash\RebrickableApi;

$key = (string) getenv('STUDSTASH_REBRICKABLE_API_KEY');
$json = ($argv[1] ?? '') === '--json' ? (string) ($argv[2] ?? '') : '';
$base = rtrim((string) ($argv[3] ?? 'https://rebrickable.com'), '/');
if ($key === '') {
    fwrite(STDERR, "No API key in STUDSTASH_REBRICKABLE_API_KEY: nothing checked.\n");
    exit(2);
}
$api = new RebrickableApi($base, $key, 1500);
$results = [];
$check = static function (string $set, string $label, array $problems) use (&$results): void {
    $results[] = ['source' => 'Rebrickable API', 'set' => $set, 'label' => $label, 'ok' => $problems === [], 'problems' => $problems];
    echo ($problems === [] ? 'ok  ' : 'FAIL') . "  $set  $label" . ($problems === [] ? '' : ': ' . implode('; ', $problems)) . "\n";
};

// two well-known parts in one batched request
$parts = $api->partsByNumbers(['3001', '3002']);
$problems = $parts['status'] === 'ok' ? [] : ["status {$parts['status']}: {$parts['error']}"];
if ($parts['status'] === 'ok') {
    foreach (['3001', '3002'] as $num) {
        if (!isset($parts['parts'][$num])) {
            $problems[] = "part $num missing from the answer";
        }
    }
    if (!in_array('3001', $parts['parts']['3001'] ?? [], true)) {
        $problems[] = 'part 3001 lists no BrickLink number 3001 in external_ids';
    }
}
$check('3001,3002', 'lego/parts/?part_nums= answers several parts with their BrickLink numbers', $problems);

// a wrong key must be refused, not answered
$wrong = (new RebrickableApi($base, 'studstash-contract-check-wrong-key', 1500))->partsByNumbers(['3001']);
$check('3001', 'a wrong key is refused (401)', $wrong['status'] === 'unauthorized' ? [] : ["status {$wrong['status']} instead of unauthorized"]);

if ($json !== '') {
    file_put_contents($json, json_encode(['results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
exit(in_array(false, array_column($results, 'ok'), true) ? 1 : 0);
