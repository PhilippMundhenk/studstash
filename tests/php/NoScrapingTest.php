<?php

declare(strict_types=1);

namespace Studstash\Tests;

/**
 * Rebrickable's terms prohibit scraping their web pages (docs/SOURCES.md, #192). The only things
 * fetched from them are the CSV dumps and pictures on cdn.rebrickable.com, and the API under
 * /api/v3/ with the user's key. Pages of rebrickable.com appear only as links the user clicks.
 */
final class NoScrapingTest extends TestCase
{
    /** @return list<string> */
    private function files(): array
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (['src', 'bin', 'public'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS)) as $f) {
                if (preg_match('/\.(php|js|mjs)$/', $f->getFilename()) === 1) {
                    $found[] = $f->getPathname();
                }
            }
        }
        $this->assertGreaterThan(50, count($found));
        return $found;
    }

    public function testRebrickableWebPagesAreOnlyLinkedNeverFetched(): void
    {
        $links = [];
        foreach ($this->files() as $file) {
            foreach (file($file) ?: [] as $n => $line) {
                if (!preg_match('#rebrickable\.com#i', $line) || preg_match('#^\s*(//|\*|/\*)#', $line)) {
                    continue;
                }
                $where = basename($file) . ':' . ($n + 1);
                $isLink = str_contains($line, 'href="https://rebrickable.com/') || str_contains($line, "'url' => \"https://rebrickable.com/sets/");
                $allowed = $isLink
                    || str_contains($line, "'base_url' => 'https://cdn.rebrickable.com/media/downloads'")
                    // the catalog's set pictures (#217): one per set, on demand, kept (terms 5.2)
                    || str_contains($line, "'pictures_base_url' => 'https://cdn.rebrickable.com/media/sets'")
                    || str_contains($line, "'api_key' => '', 'base_url' => 'https://rebrickable.com'")
                    || str_contains($line, "'rebrickable.com'")
                    || str_contains($line, 'Data courtesy of Rebrickable');
                $this->assertTrue($allowed, "$where mentions rebrickable.com in a way that could fetch a web page: " . trim($line));
                $links[] = $where;
            }
        }
        $this->assertNotEmpty($links);
    }

    public function testTheApiClientOnlyCallsApiPaths(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/RebrickableApi.php');
        preg_match_all("#(?:baseUrl\s*\.\s*|all\()\s*'(/[^']*)'#", $source, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $path) {
            $this->assertStringStartsWith('/api/v3/', $path);
        }
    }

    public function testNothingPrefetchesPicturesAndNoMocDataIsRequested(): void
    {
        foreach ($this->files() as $file) {
            $source = (string) file_get_contents($file);
            if (!in_array(basename($file), ['part-image.php', 'PartImages.php'], true)) {
                $this->assertStringNotContainsString('new PartImages(', $source, basename($file) . ' must not fetch pictures in the background (Rebrickable terms 5.2)');
            }
            $code = (string) preg_replace('#^\s*(//|\*|/\*).*$#m', '', $source);
            $this->assertDoesNotMatchRegularExpression('#/alternates/|api/v3/lego/(?:sets|mocs)/#', $code, basename($file) . ' must not request MOC data (Rebrickable terms 5.1)');
        }
        $this->assertFileDoesNotExist(dirname(__DIR__, 2) . '/src/RebrickableMocs.php');
    }

    public function testTheLdrawOmrIsOnlyLinkedNeverFetched(): void
    {
        // LDraw.org offers no download interface for programs (#203, docs/SOURCES.md): the OMR is a
        // link the user opens; the only thing fetched from library.ldraw.org is the parts library
        $uses = [];
        foreach ($this->files() as $file) {
            if (str_contains($file, '/vendor/')) {
                continue; // three.js
            }
            $code = (string) preg_replace('#^\s*(//|\*|/\*).*$#m', '', (string) file_get_contents($file));
            $this->assertDoesNotMatchRegularExpression('#/webgl/|/omr/sets\?|downloadModel|omr_fetch|omr_list#', $code, basename($file) . ' must not fetch from the LDraw OMR');
            foreach (preg_split('/\n/', $code) ?: [] as $line) {
                if (str_contains($line, 'library.ldraw.org')) {
                    $uses[] = basename($file) . ': ' . trim($line);
                }
            }
        }
        foreach ($uses as $use) {
            $this->assertMatchesRegularExpression("#OMR_SET_URL = 'https://library\\.ldraw\\.org/omr/set/'|'library_url' => 'https://library\\.ldraw\\.org/library/updates/complete\\.zip'|href=\"https://library\\.ldraw\\.org/library/official/CAreadme\\.txt\"#", $use, $use);
        }
        $this->assertCount(3, $uses);
        $this->assertFileDoesNotExist(dirname(__DIR__, 2) . '/src/OmrClient.php');
    }
}
