<?php

// The collection page. Logic and markup live in src/ (Page, templates/index.php).

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Studstash\Config;
use Studstash\I18n;
use Studstash\Library;
use Studstash\Log;
use Studstash\Mode;
use Studstash\Page;
use Studstash\SourceChain;

$config = Config::load();
$log = new Log($config->logFile());
if ($config->error !== null) {
    $log->line('config', 'ERROR: ' . $config->error);
}
[$locale, $store] = I18n::resolve($_GET, $_COOKIE, (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
if ($store) {
    setcookie('lang', $locale, ['expires' => time() + 365 * 24 * 3600, 'path' => '/', 'samesite' => 'Lax']);
}
$library = new Library($config->dataDir, $config->publicPrefix(), $log);
if (($_GET['fragment'] ?? '') === '1') {
    // the next cards for the infinite scrolling and the filters (#124)
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(Page::setCards($library, new I18n($locale), $_COOKIE, Mode::fromConfig($config), $_GET, SourceChain::enabled($config)));
    return;
}
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; object-src 'none'; frame-ancestors 'none'; base-uri 'none'");
$version = (string) max(array_map(fn (string $f): int => @filemtime(__DIR__ . "/$f") ?: 1, ['js/chrome.js', 'js/lists.js', 'js/other-sources.js', 'js/app.js', 'css/main.css']));
echo Page::index($library, new I18n($locale), $_COOKIE, $version, Mode::fromConfig($config), SourceChain::enabled($config), $_GET);
