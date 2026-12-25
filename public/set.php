<?php

// One set: its copies and its parts list. Logic and markup live in src/ (SetPage, templates/set.php).

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Studstash\Catalog;
use Studstash\Config;
use Studstash\I18n;
use Studstash\Integration;
use Studstash\Library;
use Studstash\Log;
use Studstash\Labels;
use Studstash\Mode;
use Studstash\SetPage;

$config = Config::load();
$log = new Log($config->logFile());
[$locale, $store] = I18n::resolve($_GET, $_COOKIE, (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
if ($store) {
    setcookie('lang', $locale, ['expires' => time() + 365 * 24 * 3600, 'path' => '/', 'samesite' => 'Lax']);
}
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; object-src 'none'; frame-ancestors 'none'; base-uri 'none'");
$version = (string) max(array_map(fn (string $f): int => @filemtime(__DIR__ . "/$f") ?: 1, ['js/chrome.js', 'js/set.js', 'js/pictures.js', 'js/corrections.js', 'js/missing.js', 'js/ldraw.js', 'js/labels.js', 'css/main.css', 'css/corrections.css', 'css/parts.css', 'css/set.css']));
[$status, $html] = SetPage::render(new Library($config->dataDir, $config->publicPrefix(), $log), new Catalog($config->dataDir), new I18n($locale), $_COOKIE, $version, (string) ($_GET['id'] ?? ''), Mode::fromConfig($config), Labels::fromConfig($config), (bool) $config->get('omr', 'enabled'), Integration::fromConfig($config)->studbench(), (bool) $config->get('sources', 'cobi_manuals'), $config->legoLocale());
http_response_code($status);
echo $html;
