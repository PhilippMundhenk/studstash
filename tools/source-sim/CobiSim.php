<?php

declare(strict_types=1);

namespace Studstash\SourceSim;

/**
 * Imitates COBI's manuals (#62) with synthetic sets: the catalog /manuals-catalog and
 * /manuals-catalog/page,2 with theme links, the theme pages with links to the manuals (absolute on
 * the simulator, relative, and one on another host that must be ignored), and each manual's PDF and
 * cover below /instructions/<theme>/<manual>/files/assets/. Set 9001 has two versions, 9002 a second
 * edition (9002-s2), 9003's PDF is missing (404). /broken/manuals-catalog answers 500.
 *
 * COBI's shop on cobi.com (#207), in the shape of the real one: /sitemap.xml lists the product and
 * page sitemaps (and a French copy that must be ignored); /sitemap_products_1.xml has the sets of
 * SHOP with a picture below /cdn/shop/files/ and a title "COBI <name>: Set #<number>", plus a gift
 * card without a number and a set whose picture is on another host. /service is a 404 and the page
 * sitemap has no manuals. Below /limited/ every shop path answers 429 with Retry-After: 120; below
 * /back/ the shop has manuals again (/back/service links PDFs); below /pagesback/ the page sitemap
 * lists a building instructions page; below /halfpages/ only the page sitemap answers 429.
 */
final class CobiSim
{
    /** theme path => [manual folder => link text] */
    public const THEMES = [
        'tanks,1' => ['9001-v1-cobi' => '9001 Sample Tank (v.1)', '9001-v2-cobi' => '9001 Sample Tank (v.2)', '9003-cobi' => '9003 Missing Manual'],
        'planes,2' => ['9002-cobi' => '9002 -&nbsp;Sample Plane', '9002-s2-cobi' => '9002/s2 - Sample Plane Gold'],
        'boats,3' => ['9004-cobi' => '9004 Sample Boat'],
    ];

    /** number => name of the sets the simulated shop sells */
    public const SHOP = ['9001' => 'Sample Tank', '9004' => 'Sample Boat', '9005' => 'Shop Only Truck', '9006-s2' => 'Sample Jet Gold'];

    /** @return array{0: int, 1: string, 2: string, 3?: array<string, string>}|null null: not a COBI path */
    public function handle(string $path, string $base): ?array
    {
        $shop = $this->shop($path, $base);
        if ($shop !== null) {
            return $shop;
        }
        if ($path === '/broken/manuals-catalog') {
            return [500, 'text/plain', 'simulated failure'];
        }
        if (preg_match('#^/manuals-catalog(?:/page,([0-9]+))?$#', $path, $m)) {
            $page = (int) ($m[1] ?? 1);
            $themes = match ($page) {
                1 => ['tanks,1', 'planes,2'],
                2 => ['planes,2', 'boats,3'],
                default => ['tanks,1'],
            };
            $html = '<ul>' . implode('', array_map(fn (string $t): string => "<li><a href=\"/manuals-catalog/$t\">$t</a></li>", $themes)) . '</ul><a href="/manuals-catalog/page,2">2</a>';
            return [200, 'text/html; charset=utf-8', "<html><body>$html</body></html>"];
        }
        if (preg_match('#^/manuals-catalog/([a-z0-9-]+,[0-9]+)$#', $path, $m) && isset(self::THEMES[$m[1]])) {
            $theme = explode(',', $m[1])[0];
            $html = '<ul>';
            $n = 0;
            foreach (self::THEMES[$m[1]] as $folder => $text) {
                // the first link of a theme is relative, as some on the real pages are
                $href = ($n++ === 0 ? '' : $base) . "/instructions/$theme/$folder/";
                $html .= "<li><a title=\"x\" href=\"$href\" target=\"_blank\">$text</a></li>";
            }
            $html .= '<li><a href="https://elsewhere.example/instructions/x/9001-cobi/">9001 Elsewhere</a></li><li><a href="' . $base . '/instructions/x/no-number/">Catalogue</a></li></ul>';
            return [200, 'text/html; charset=utf-8', "<html><body>$html</body></html>"];
        }
        if (preg_match('#^/instructions/([a-z0-9-]+)/([a-z0-9-]+)/files/assets/(common/downloads/publication\.pdf|cover300\.jpg)$#', $path, $m)) {
            if ($m[2] === '9003-cobi' || !$this->exists($m[1], $m[2])) {
                return [404, 'text/plain', 'not found'];
            }
            return str_ends_with($m[3], '.pdf')
                ? [200, 'application/pdf', Simulator::pdf("COBI {$m[2]}", 2)]
                : [200, 'image/jpeg', Simulator::picture("{$m[2]}.jpg", true)];
        }
        return null;
    }

    /** @return array{0: int, 1: string, 2: string, 3?: array<string, string>}|null */
    private function shop(string $path, string $base): ?array
    {
        if (!preg_match('#^(/limited|/back|/pagesback|/halfpages)?(/sitemap\.xml|/sitemap_products_1\.xml|/sitemap_pages_1\.xml|/service|/cdn/shop/files/[\w.-]+\.png)$#', $path, $m)) {
            return null;
        }
        [, $prefix, $rest] = $m;
        $xml = 'application/xml; charset=utf-8';
        $root = $base . $prefix;
        return match (true) {
            $prefix === '/limited', $prefix === '/halfpages' && $rest === '/sitemap_pages_1.xml' => [429, 'text/plain', 'local_rate_limited', ['Retry-After' => '120']],
            $rest === '/sitemap.xml' => [200, $xml, '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                . "<sitemap><loc>$root/sitemap_products_1.xml?from=1&amp;to=9</loc></sitemap>"
                . "<sitemap><loc>$root/sitemap_pages_1.xml?from=1&amp;to=9</loc></sitemap>"
                . "<sitemap><loc>$root/fr-fr/sitemap_products_1.xml?from=1&amp;to=9</loc></sitemap></sitemapindex>"],
            $rest === '/sitemap_products_1.xml' => [200, $xml, $this->products($root)],
            $rest === '/sitemap_pages_1.xml' => [200, $xml, '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                . "<url><loc>$root/pages/contact</loc></url><url><loc>$root/pages/faq</loc></url>"
                . ($prefix === '/pagesback' ? "<url><loc>$root/pages/building-instructions</loc></url>" : '') . '</urlset>'],
            $rest === '/service' => $prefix === '/back'
                ? [200, 'text/html; charset=utf-8', "<html><body><a href=\"$root/files/9001-manual.pdf\">9001</a></body></html>"]
                : [404, 'text/html', '<html><body>Page not found. Free shipping, clear instructions in every box.</body></html>'],
            default => [200, 'image/png', Simulator::picture(basename($rest), false)],
        };
    }

    private function products(string $root): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'
            . "<url><loc>$root/</loc></url>";
        foreach (self::SHOP as $number => $name) {
            $handle = 'cobi-' . strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name)) . '-set-' . $number;
            $xml .= "<url><loc>$root/products/$handle</loc><image:image><image:loc>$root/cdn/shop/files/$number-box-front.png?v=17</image:loc>"
                . '<image:title>COBI ' . htmlspecialchars($name, ENT_XML1) . " : Set #$number</image:title></image:image></url>";
        }
        return $xml . "<url><loc>$root/products/gift-card</loc><image:image><image:loc>$root/cdn/shop/files/card.png</image:loc><image:title>Gift card</image:title></image:image></url>"
            . "<url><loc>$root/products/cobi-elsewhere-set-9007</loc><image:image><image:loc>https://elsewhere.example/9007.png</image:loc><image:title>COBI Elsewhere</image:title></image:image></url>"
            . '</urlset>';
    }

    private function exists(string $theme, string $folder): bool
    {
        foreach (self::THEMES as $path => $manuals) {
            if (explode(',', $path)[0] === $theme && isset($manuals[$folder])) {
                return true;
            }
        }
        return false;
    }
}
