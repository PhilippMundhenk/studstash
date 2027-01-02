<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Api;
use Studstash\Backfill;
use Studstash\Config;
use Studstash\Downloader;
use Studstash\Files;
use Studstash\HttpClient;
use Studstash\SourceChain;
use Studstash\Library;
use Studstash\Log;
use Studstash\ManualSets;
use Studstash\SourceSim\Simulator;
use Studstash\I18n;
use Studstash\Mode;
use Studstash\Response;

final class ApiTest extends TestCase
{
    private Api $api;
    private const OK = ['HTTP_X_STUDSTASH' => '1', 'HTTP_HOST' => 'studstash.local:8080'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = Api::fromConfig(Config::load([
            'STUDSTASH_DATA_DIR' => $this->dir,
            'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log",
            'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets',
            'STUDSTASH_SOURCES_ARCHIVE_ORG_BASE_URL' => SimServer::url(),
            'STUDSTASH_SOURCES_BRICKINSTRUCTIONS_BASE_URL' => SimServer::url(),
            'STUDSTASH_HTTP_TIMEOUT' => '5',
            'STUDSTASH_HTTP_DELAY_MS' => '0',
            'STUDSTASH_QUEUE_AUTOSTART' => '0',
        ]), new I18n('en'));
        $this->file('30640/name.txt', 'Cute Pug');
    }

    /** Most tests act in advanced mode; testSimpleMode... checks the refusals. */
    private function post(string $action, array $post, array $server = self::OK, array $cookie = [Mode::COOKIE => 'advanced']): Response
    {
        return $this->api->handle('POST', $action, $post, $server, [], $cookie);
    }

    public function testHealthAndLog(): void
    {
        $this->assertSame(['ok' => true, 'version' => 'dev', 'data' => 'ok'], $this->api->handle('GET', 'health', [], [])->data());
        $missing = $this->api->handle('GET', 'log', [], []);
        $this->assertSame('text/plain; charset=utf-8', $missing->contentType);
        $this->assertStringContainsString('Log file not found', $missing->body);
        $this->post('rename', ['set_id' => '30640', 'name' => 'Pug']);
        $this->assertStringContainsString("[api] renamed set 30640 to 'Pug'", $this->api->handle('GET', 'log', [], [])->body);
    }

    public function testRefusals(): void
    {
        $this->assertSame(404, $this->api->handle('GET', 'nope', [], [])->status);
        $this->assertSame(405, $this->api->handle('GET', 'delete', ['set_id' => '30640'], self::OK)->status);
        $this->assertSame(403, $this->post('delete', ['set_id' => '30640'], ['HTTP_HOST' => 'x'])->status, 'no X-Studstash header');
        $this->assertSame(403, $this->post('delete', ['set_id' => '30640'], self::OK + ['HTTP_ORIGIN' => 'https://evil.example'])->status);
        $this->assertSame(403, $this->post('delete', ['set_id' => '30640'], self::OK + ['HTTP_ORIGIN' => 'null'])->status);
        $this->assertSame(['ok' => false, 'error' => 'No set ID given'], $this->post('delete', ['set_id' => ' '])->data());
        $this->assertDirectoryExists("{$this->dir}/30640");
    }

    public function testSameOrigin(): void
    {
        $this->assertTrue(Api::sameOrigin(self::OK + ['HTTP_ORIGIN' => 'http://studstash.local:8080']));
        $this->assertTrue(Api::sameOrigin(['HTTP_X_STUDSTASH' => '1', 'HTTP_HOST' => 'a', 'HTTP_ORIGIN' => 'https://A']));
        $this->assertFalse(Api::sameOrigin(self::OK + ['HTTP_ORIGIN' => 'http://studstash.local']));
    }

    public function testRenameAndSold(): void
    {
        $this->assertSame(['ok' => true, 'name' => 'Pug'], $this->post('rename', ['set_id' => 'lego/30640', 'name' => ' Pug '])->data());
        $this->assertSame(400, $this->post('rename', ['set_id' => '30640', 'name' => ''])->status);
        $sold = $this->post('sold', ['set_id' => '30640', 'sold' => '1']);
        $this->assertSame(['ok' => true, 'sold' => true, 'sold_on' => date('Y-m-d')], $sold->data());
        $this->assertSame(['ok' => true, 'sold' => false, 'sold_on' => null], $this->post('sold', ['set_id' => '30640', 'sold' => '0'])->data());
        $this->assertSame('sold must be 0 or 1', $this->post('sold', ['set_id' => '30640', 'sold' => 'maybe'])->data()['error']);
        $this->assertSame(400, $this->post('sold', ['set_id' => '../etc', 'sold' => '1'])->status);
    }

    public function testDelete(): void
    {
        $this->assertSame(400, $this->post('delete', ['set_id' => '../30640'])->status);
        $this->assertSame(['ok' => true], $this->post('delete', ['set_id' => '30640'])->data());
        $this->assertDirectoryDoesNotExist("{$this->dir}/30640");
    }

    public function testDownloadSeveralSets(): void
    {
        $r = $this->post('download', ['set_id' => '10002, 6080-1,10002']);
        $this->assertSame(['ok' => true, 'results' => ['lego/10002' => true, 'lego/6080-1' => true], 'sources' => ['lego/10002' => 'lego.com', 'lego/6080-1' => 'lego.com'], 'no_instructions' => []], $r->data());
        $this->assertDirectoryExists("{$this->dir}/sets/lego/6080-1");
    }

    public function testDownloadFailures(): void
    {
        $bad = $this->post('download', ['set_id' => '10002,abc']);
        $this->assertSame([400, 'Invalid set id: abc'], [$bad->status, $bad->data()['error']]);
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/10002", 'nothing is downloaded when one id is invalid');
        $this->assertSame('No set ID given', $this->post('download', ['set_id' => ',,'])->data()['error']);
        $failed = $this->post('download', ['set_id' => '10002,99999']);
        $this->assertSame(500, $failed->status);
        $this->assertSame(['lego/10002' => true, 'lego/99999' => false], $failed->data()['results']);
        $this->assertStringStartsWith('Download failed. lego/99999: no source knows this set (lego.com: failed to fetch', $failed->data()['error']);
        $this->assertSame(['lego/10002' => 'lego.com'], $failed->data()['sources']);
        $this->assertSame(['lego/99999' => 'not_found'], $failed->data()['kinds']);
        $this->assertSame(['invalid', 'abc'], [$bad->data()['kind'], $bad->data()['invalid']]);
    }

    public function testOnlyNewNamesOwnedSetsInsteadOfDownloading(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\nquantity: 2\n");
        $r = $this->post('download', ['set_id' => '10002, 30640, 10001', 'only_new' => '1']);
        $this->assertSame(409, $r->status);
        $this->assertSame([
            'lego/10002' => ['name' => 'Tiny Car', 'number' => '10002', 'quantity' => 2],
            'lego/30640' => ['name' => 'Cute Pug', 'number' => '30640', 'quantity' => 1],
        ], $r->data()['owned']);
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/10001", 'nothing is downloaded');
        $this->assertSame(200, $this->post('download', ['set_id' => '10001', 'only_new' => '1'])->status);
        $this->assertSame(200, $this->post('download', ['set_id' => '10002'])->status, 'without only_new an owned set is refreshed');
    }

    public function testSimpleModeRefusesChangesOnTheServer(): void
    {
        $simple = [];
        foreach ([['delete', ['set_id' => '30640']], ['rename', ['set_id' => '30640', 'name' => 'x']], ['sold', ['set_id' => '30640', 'sold' => '1']], ['brand', ['brand' => 'acme', 'name' => 'Acme']], ['download', ['set_id' => '10002', 'source' => 'lego.com']], ['quantity', ['set_id' => '30640', 'quantity' => '2']], ['catalog_refresh', []], ['backfill', []]] as [$action, $data]) {
            $r = $this->post($action, $data, self::OK, $simple);
            $this->assertSame([403, 'simple_mode'], [$r->status, $r->data()['kind']], $action);
        }
        $this->assertDirectoryExists("{$this->dir}/30640");
        $again = $this->post('download', ['set_id' => '30640'], self::OK, $simple);
        $this->assertSame([409, 'Cute Pug'], [$again->status, $again->data()['owned']['lego/30640']['name']], 'simple mode never downloads an owned set again');
        $this->assertSame(200, $this->post('download', ['set_id' => '10002'], self::OK, $simple)->status);
        $this->assertSame(['ok' => true, 'advanced' => false, 'pin' => false], $this->api->handle('GET', 'mode', [], [], [], [])->data());
        $this->assertTrue($this->api->handle('GET', 'mode', [], [], [], [Mode::COOKIE => 'advanced'])->data()['advanced']);
    }

    public function testSwitchMode(): void
    {
        $r = $this->post('mode', ['mode' => 'advanced'], self::OK, []);
        $this->assertSame(['ok' => true, 'advanced' => true], $r->data());
        $this->assertSame(['Set-Cookie: studstash_mode=advanced; Path=/; Max-Age=31536000; SameSite=Strict; HttpOnly'], $r->headers);
        $this->assertStringContainsString('studstash_mode=simple;', $this->post('mode', ['mode' => 'simple'])->headers[0]);
        $this->assertSame(400, $this->post('mode', ['mode' => 'expert'])->status);
        $this->assertSame(403, $this->post('mode', ['mode' => 'advanced'], ['HTTP_HOST' => 'x'])->status, 'no X-Studstash header');

        file_put_contents("{$this->dir}/config.json", '{"admin": {"pin": "2468"}}');
        $api = Api::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log"]), new I18n('en'));
        $wrong = $api->handle('POST', 'mode', ['mode' => 'advanced', 'pin' => '1111'], self::OK);
        $this->assertSame([403, 'wrong_pin', []], [$wrong->status, $wrong->data()['kind'], $wrong->headers]);
        $right = $api->handle('POST', 'mode', ['mode' => 'advanced', 'pin' => '2468'], self::OK);
        $this->assertMatchesRegularExpression('/^Set-Cookie: studstash_mode=advanced\.[0-9a-f]{64};/', $right->headers[0]);
        $this->assertSame(403, $api->handle('POST', 'delete', ['set_id' => '30640'], self::OK, [], [Mode::COOKIE => 'advanced'])->status, 'the plain cookie does not count with a PIN');
        $this->assertSame(200, $api->handle('POST', 'delete', ['set_id' => '30640'], self::OK, [], [Mode::COOKIE => (new Mode('2468'))->cookieValue()])->status);
        $this->assertStringContainsString('wrong admin PIN', (string) file_get_contents("{$this->dir}/studstash.log"));
        $this->assertTrue($api->handle('GET', 'mode', [], [])->data()['pin']);
    }

    public function testApiBuiltByHandAllowsEverything(): void
    {
        $api = new Api(new \Studstash\Library($this->dir), new \Studstash\Log("{$this->dir}/x.log"), new I18n('en'), fn () => null);
        $this->assertSame(['ok' => true, 'advanced' => true], $api->handle('POST', 'mode', ['mode' => 'simple'], self::OK)->data());
        $this->assertTrue($api->handle('GET', 'mode', [], [])->data()['advanced']);
    }

    public function testAddCopyOnlyAddsAndWorksInSimpleMode(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\nquantity: 2\n");
        $r = $this->post('add_copy', ['set_id' => 'lego/10002'], self::OK, []);
        $this->assertSame(['ok' => true, 'quantity' => 3], $r->data());
        $this->assertStringContainsString("quantity: 3\n", (string) file_get_contents("{$this->dir}/sets/lego/10002/set.txt"));
        $this->assertSame(['ok' => true, 'quantity' => 2], $this->post('add_copy', ['set_id' => '30640'])->data(), 'an old folder');
        $this->assertSame(400, $this->post('add_copy', ['set_id' => '99999'])->status);
        $this->assertSame(400, $this->post('add_copy', ['set_id' => '../x'])->status);
        $this->assertSame('source', $this->post('download', ['set_id' => '10002', 'source' => 'nowhere'])->data()['kind']);
    }

    public function testTags(): void
    {
        $this->assertSame([], $this->api->handle('GET', 'tags', [], [])->data()['groups']);
        $r = $this->post('tag_group_add', ['name' => 'Location', 'mandatory' => '1']);
        $this->assertSame(['location'], array_keys($r->data()['groups']));
        $this->assertSame('location', $r->data()['slug']);
        $this->assertTrue($this->post('tag_value_add', ['group' => 'location', 'value' => 'Basement'])->data()['ok']);
        $this->assertTrue($this->post('tag_value_add', ['group' => 'location', 'value' => 'Kid 1'])->data()['ok']);
        $this->assertSame(400, $this->post('tag_value_add', ['group' => 'location', 'value' => 'kid 1'])->status);
        $this->assertTrue($this->post('tag_group_mandatory', ['group' => 'location', 'mandatory' => '0'])->data()['ok']);
        $set = $this->post('tags_set', ['set_ids' => '30640', 'tags' => ['location' => 'Basement']]);
        $this->assertSame(['ok' => true, 'tags' => ['30640' => ['location' => 'Basement']]], $set->data());
        $this->assertSame(400, $this->post('tags_set', ['set_ids' => '', 'tags' => []])->status);
        $this->assertSame('99999: Set not found', $this->post('tags_set', ['set_ids' => '99999', 'tags' => ['location' => 'Basement']])->data()['error']);
        // simple mode: groups are refused, tags only added
        $this->assertSame(403, $this->post('tag_group_add', ['name' => 'X'], self::OK, [])->status);
        $this->assertSame(['location' => 'Basement'], $this->post('tags_set', ['set_ids' => '30640', 'tags' => ['location' => 'Kid 1']], self::OK, [])->data()['tags']['30640']);
        $this->assertTrue($this->post('tag_value_rename', ['group' => 'location', 'value' => 'Basement', 'new' => 'Cellar'])->data()['ok']);
        $this->assertStringContainsString('tag: location=Cellar', (string) file_get_contents("{$this->dir}/30640/set.txt"));
        $this->assertTrue($this->post('tag_value_remove', ['group' => 'location', 'value' => 'Cellar'])->data()['ok']);
        $this->assertTrue($this->post('tag_group_remove', ['group' => 'location'])->data()['ok']);
        $this->assertStringContainsString('tag_group_add Location', (string) file_get_contents("{$this->dir}/studstash.log"));
    }

    public function testErrorKinds(): void
    {
        $this->assertSame('not_found', Api::errorKind('no source knows this set (lego.com: HTTP 404)'));
        $this->assertSame('not_found', Api::errorKind('no asset URLs found: set may be retired'));
        $this->assertSame('partial', Api::errorKind('1 of 5 files failed'));
        $this->assertSame('failed', Api::errorKind('all downloads failed'));
        $this->assertSame('failed', Api::errorKind("data folder '/x' does not exist"));
    }

    private function catalog(): void
    {
        $this->file('catalog/rebrickable/sets.csv', "set_num,name,year,theme_id,num_parts,img_url\n"
            . "6080-1,Old Castle,1984,1,600,\n6080-2,Old Castle Reissue,1990,1,610,\n10002-1,Tiny Car,2005,1,50,\n");
    }

    public function testVariantsAreOfferedForTheNumber(): void
    {
        $this->assertSame(['ok' => true, 'id' => 'lego/6080', 'candidates' => [], 'ambiguous' => false], $this->api->handle('GET', 'variants', ['set_id' => '6080'], [])->data(), 'no catalog file');
        $this->catalog();
        $api = $this->api;
        $r = $api->handle('GET', 'variants', ['set_id' => '6080'], []);
        $this->assertSame(200, $r->status);
        $this->assertSame(['lego/6080-1', 'lego/6080-2'], array_column($r->data()['candidates'], 'id'));
        $this->assertTrue($r->data()['ambiguous']);
        $this->assertSame('Old Castle Reissue', $r->data()['candidates'][1]['name']);
        $this->assertFalse($api->handle('GET', 'variants', ['set_id' => '10002'], [])->data()['ambiguous']);
        $this->assertFalse($api->handle('GET', 'variants', ['set_id' => '6080-2'], [])->data()['ambiguous']);
        $this->assertSame([], $api->handle('GET', 'variants', ['set_id' => '99999'], [])->data()['candidates']);
        $this->assertSame(400, $api->handle('GET', 'variants', ['set_id' => '../x'], [])->status);
    }

    public function testAnAmbiguousNumberIsNotDownloadedUntilChosen(): void
    {
        $this->catalog();
        $api = $this->api;
        $r = $api->handle('POST', 'download', ['set_id' => '10002, 6080'], self::OK);
        $this->assertSame(409, $r->status);
        $this->assertTrue($r->data()['needs_choice']);
        $this->assertSame(['lego/6080'], array_keys($r->data()['choices']));
        $this->assertSame(['lego/6080-1', 'lego/6080-2'], array_column($r->data()['choices']['lego/6080'], 'id'));
        $this->assertStringContainsString('lego/6080', $r->data()['error']);
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/10002", 'nothing is downloaded before the choice');

        $chosen = $api->handle('POST', 'download', ['set_id' => '10002,6080-2'], self::OK);
        $this->assertSame(200, $chosen->status);
        $this->assertDirectoryExists("{$this->dir}/sets/lego/6080-2");
        $this->assertStringContainsString("year: 1990\n", (string) file_get_contents("{$this->dir}/sets/lego/6080-2/set.txt"));
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/6080");
    }

    public function testAFolderWithoutAVariantKeepsWorking(): void
    {
        $this->catalog();
        $api = $this->api;
        $this->file('sets/lego/6080/set.txt', "name: Mine\n");
        // refreshing an owned set is an advanced-mode change (#14)
        $this->assertSame(200, $this->post('download', ['set_id' => '6080'])->status);
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/6080-1");
    }

    /** an Api that accepts the files of the tests as uploads, as PHP would after a real upload */
    private function uploadApi(): Api
    {
        $log = new Log("{$this->dir}/studstash.log");
        $library = new Library($this->dir, '/downloads', $log);
        return new Api($library, $log, new I18n('en'), fn () => null, [], null, new ManualSets($library, $log), is_file(...));
    }

    /** @return array<string, mixed> one entry of $_FILES with several files */
    private function files(array $paths, array $errors = []): array
    {
        return [
            'name' => array_map('basename', $paths),
            'tmp_name' => $paths,
            'error' => $errors + array_fill(0, count($paths), UPLOAD_ERR_OK),
        ];
    }

    public function testAddASetByHand(): void
    {
        $api = $this->uploadApi();
        $pdf = $this->file('up/a.pdf', '%PDF-1.4');
        $jpg = $this->file('up/p.jpg', (string) base64_decode(Simulator::JPEG));
        $png = $this->file('up/front.png', (string) base64_decode(Simulator::PNG));
        $files = ['instructions' => $this->files([$pdf, $jpg]), 'cover' => ['name' => 'front.png', 'tmp_name' => $png, 'error' => 0]];
        $r = $api->handle('POST', 'add', ['brand' => 'nanoblock', 'number' => 'NBH-9', 'name' => 'Sample Bird'], self::OK, $files);
        $this->assertSame(['ok' => true, 'id' => 'nanoblock/NBH-9'], $r->data());
        $this->assertFileExists("{$this->dir}/sets/nanoblock/NBH-9/cover.png");
        $this->assertFileExists("{$this->dir}/sets/nanoblock/NBH-9/instruction-1.pdf");

        // no number: made from the name, and numbered on when it exists
        $noCover = ['cover' => ['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE]];
        $first = $api->handle('POST', 'add', ['name' => "Grandma's Castle"], self::OK, $noCover)->data();
        $second = $api->handle('POST', 'add', ['brand' => 'custom', 'name' => "Grandma's Castle"], self::OK, [])->data();
        $this->assertSame(['custom/grandma-s-castle', 'custom/grandma-s-castle-2'], [$first['id'], $second['id']]);
        $this->assertSame(409, $api->handle('POST', 'add', ['brand' => 'nanoblock', 'number' => 'NBH-9', 'name' => 'Again'], self::OK, [])->status);
    }

    public function testAddRefusals(): void
    {
        $api = $this->uploadApi();
        $post = fn (array $fields, array $files = [], array $server = self::OK): Response => $api->handle('POST', 'add', $fields, $server, $files);
        $this->assertSame(403, $post(['name' => 'x'], [], ['HTTP_HOST' => 'x'])->status, 'no X-Studstash header');
        $this->assertSame(405, $api->handle('GET', 'add', ['name' => 'x'], self::OK)->status);
        $this->assertSame([400, 'Unknown brand: acme'], [$post(['brand' => 'acme', 'name' => 'x'])->status, $post(['brand' => 'acme', 'name' => 'x'])->data()['error']]);
        $this->assertSame('Invalid set number: ../x', $post(['number' => '../x', 'name' => 'x'])->data()['error']);
        $this->assertSame('Invalid set number: abc', $post(['brand' => 'lego', 'number' => 'abc', 'name' => 'x'])->data()['error']);
        $this->assertSame('A set needs a name', $post(['name' => ' '])->data()['error']);

        $pdf = $this->file('up/a.pdf', '%PDF-1.4');
        $big = ['instructions' => $this->files([$pdf], [UPLOAD_ERR_INI_SIZE]), 'cover' => ['name' => 'c.png', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE]];
        $this->assertSame('a.pdf is larger than the server accepts (upload_max_filesize, post_max_size)', $post(['name' => 'x'], $big)->data()['error']);
        $partial = ['instructions' => $this->files([$pdf], [UPLOAD_ERR_PARTIAL])];
        $this->assertSame('a.pdf was not uploaded completely (error 3)', $post(['name' => 'x'], $partial)->data()['error']);
        $badCover = ['cover' => ['name' => 'c.png', 'tmp_name' => $pdf, 'error' => UPLOAD_ERR_CANT_WRITE]];
        $this->assertSame('c.png was not uploaded completely (error 7)', $post(['name' => 'x'], $badCover)->data()['error']);
        $this->assertSame('a.pdf is not an uploaded file', $this->api->handle('POST', 'add', ['name' => 'x'], self::OK, ['instructions' => $this->files([$pdf])])->data()['error'], 'a path that PHP did not receive');
        $this->assertSame('x is not an uploaded file', $this->api->handle('POST', 'add', ['name' => 'x'], self::OK, ['instructions' => ['name' => 'x', 'tmp_name' => '/etc/passwd', 'error' => 0]])->data()['error']);
        $this->assertSame([], glob("{$this->dir}/sets/custom/*") ?: []);
    }

    public function testBackfillStatusAndStart(): void
    {
        $log = new Log("{$this->dir}/studstash.log");
        $library = new Library($this->dir, '/downloads', $log);
        $backfill = new Backfill($library, new Downloader($library, new SourceChain([]), new HttpClient(1, 0), $log), null, $log);
        $started = 0;
        $api = new Api($library, $log, new I18n('en'), fn () => null, [], null, null, null, $backfill, function () use (&$started): bool {
            $started++;
            return true;
        });
        $this->assertSame(['ok' => true, 'counts' => ['done' => 0, 'missing' => 0, 'error' => 0], 'ambiguous' => [], 'running' => false], $api->handle('GET', 'backfill', [], [])->data());
        $this->assertSame(403, $api->handle('POST', 'backfill', [], ['HTTP_HOST' => 'x'])->status);
        $this->assertSame(['ok' => true, 'started' => true], $api->handle('POST', 'backfill', [], self::OK)->data());
        $this->assertSame(1, $started);

        mkdir("{$this->dir}/locks", 0777, true);
        $held = fopen("{$this->dir}/locks/backfill.lock", 'c');
        flock($held, LOCK_EX);
        $this->assertTrue($api->handle('GET', 'backfill', [], [])->data()['running']);
        $this->assertSame(['ok' => true, 'started' => false], $api->handle('POST', 'backfill', [], self::OK)->data());
        $this->assertSame(1, $started, 'not started twice');
        flock($held, LOCK_UN);

        $broken = new Api($library, $log, new I18n('en'), fn () => null, [], null, null, null, null, null);
        $this->assertSame(500, $broken->handle('POST', 'backfill', [], self::OK)->status);
        $this->assertSame(['ok' => true], $broken->handle('GET', 'backfill', [], [])->data());
    }

    public function testTheBackfillCanReallyBeStartedInTheBackground(): void
    {
        Files::removeTree("{$this->dir}/30640");
        putenv("STUDSTASH_DATA_DIR={$this->dir}");
        putenv("STUDSTASH_LOG_FILE={$this->dir}/background.log");
        try {
            $this->assertTrue(Api::spawnBackfill());
            for ($i = 0; $i < 100 && !str_contains((string) @file_get_contents("{$this->dir}/background.log"), 'finished'); $i++) {
                usleep(100000);
            }
        } finally {
            putenv('STUDSTASH_DATA_DIR');
            putenv('STUDSTASH_LOG_FILE');
        }
        $this->assertStringContainsString('[backfill] finished — 0 checked', (string) file_get_contents("{$this->dir}/background.log"));
    }

    public function testBrands(): void
    {
        $this->assertSame(['lego', 'nanoblock', 'blocki', 'cobi', 'mouldking', 'custom'], array_column($this->api->handle('GET', 'brands', [], [])->data()['brands'], 'id'));
        $this->assertSame(200, $this->post('brand', ['name' => 'Sluban'])->status);
        $list = $this->api->handle('GET', 'brands', [], [])->data()['brands'];
        $this->assertSame(['id' => 'sluban', 'name' => 'Sluban', 'built_in' => false], end($list));
        $this->assertSame([400, 'The brand sluban exists already'], [$this->post('brand', ['name' => 'Sluban'])->status, $this->post('brand', ['name' => 'Sluban'])->data()['error']]);
        $this->assertSame(400, $this->post('brand', ['brand' => '../x', 'name' => 'x'])->status);
        $this->assertSame(403, $this->post('brand', ['name' => 'Evil'], ['HTTP_HOST' => 'x'])->status);
    }

    public function testSourcesAreListed(): void
    {
        $r = $this->api->handle('GET', 'sources', [], []);
        $this->assertSame(['ok' => true, 'sources' => ['lego.com' => true, 'archive.org' => true, 'brickinstructions.com' => false, 'cobi.eu' => true]], $r->data());
    }

    public function testDownloadFallsBackAndNamesTheSource(): void
    {
        $r = $this->post('download', ['set_id' => '6081, 6083']);
        $this->assertSame(200, $r->status);
        $this->assertSame(['lego/6081' => 'archive.org', 'lego/6083' => 'lego.com'], $r->data()['sources']);
        $this->assertSame(['lego/6083'], $r->data()['no_instructions']);
    }

    public function testOneSourceCanBeChosen(): void
    {
        $this->assertSame(['lego/6081' => 'archive.org'], $this->post('download', ['set_id' => '6081', 'source' => 'archive.org'])->data()['sources']);
        $wrong = $this->post('download', ['set_id' => '10002', 'source' => 'archive.org']);
        $this->assertSame(500, $wrong->status);
        $this->assertStringContainsString('archive.org: no item with 10002', $wrong->data()['error']);
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/10002");
        foreach (['brickinstructions.com', 'nope'] as $off) {
            $r = $this->post('download', ['set_id' => '6082', 'source' => $off]);
            $this->assertSame([400, "Unknown or disabled source: $off"], [$r->status, $r->data()['error']]);
        }
    }

    public function testBrokenConfigIsLogged(): void
    {
        $this->file('config.json', 'nope');
        Api::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log"]), new I18n('en'));
        $this->assertStringContainsString('[config] ERROR:', (string) file_get_contents("{$this->dir}/studstash.log"));
    }

    public function testPicturesAndTheShopPageOfASet(): void
    {
        // #217: add pictures, choose the main picture, replace the shop address; advanced mode only
        $api = $this->uploadApi();
        $this->file('sets/lego/10001/set.txt', "name: Plane\nimage: 10001_Box1_v29.png\n");
        $this->file('sets/lego/10001/10001_Box1_v29.png', (string) base64_decode(Simulator::PNG));
        $png = $this->file('up/pasted.png', (string) base64_decode(Simulator::PNG));
        $advanced = [Mode::COOKIE => 'advanced'];
        $added = $api->handle('POST', 'add_pictures', ['set_id' => 'lego/10001'], self::OK, ['pictures' => $this->files([$png])], $advanced)->data();
        $this->assertTrue($added['ok']);
        $file = $added['added'][0];
        $this->assertFileExists("{$this->dir}/sets/lego/10001/$file");
        $this->assertStringContainsString("image: 10001_Box1_v29.png\n", (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt"), 'added, not made the main picture');

        $this->assertSame(['ok' => true], $api->handle('POST', 'main_picture', ['set_id' => 'lego/10001', 'file' => $file], self::OK, [], $advanced)->data());
        $this->assertStringContainsString("image: $file\n", (string) file_get_contents("{$this->dir}/sets/lego/10001/set.txt"));
        $this->assertSame(['ok' => false, 'error' => 'Not a picture of this set'], $api->handle('POST', 'main_picture', ['set_id' => 'lego/10001', 'file' => 'set.txt'], self::OK, [], $advanced)->data());

        $url = 'https://www.lego.com/de-de/product/sample-propeller-plane-10001';
        $this->assertSame(['ok' => true, 'url' => $url], $api->handle('POST', 'shop_url', ['set_id' => 'lego/10001', 'url' => $url], self::OK, [], $advanced)->data());
        $this->assertSame(400, $api->handle('POST', 'shop_url', ['set_id' => 'lego/10001', 'url' => 'https://evil.example/'], self::OK, [], $advanced)->status);

        // refusals: no file, not a picture, an upload error, simple mode
        $this->assertSame(['ok' => false, 'error' => 'No picture given'], $api->handle('POST', 'add_pictures', ['set_id' => 'lego/10001'], self::OK, [], $advanced)->data());
        $text = $this->file('up/t.png', 'text');
        $this->assertSame('t.png is not a JPEG or PNG picture', $api->handle('POST', 'add_pictures', ['set_id' => 'lego/10001'], self::OK, ['pictures' => $this->files([$text])], $advanced)->data()['error']);
        $this->assertStringContainsString('is larger than the server accepts', (string) $api->handle('POST', 'add_pictures', ['set_id' => 'lego/10001'], self::OK, ['pictures' => $this->files([$png], [UPLOAD_ERR_INI_SIZE])], $advanced)->data()['error']);
        foreach (['add_pictures', 'main_picture', 'shop_url'] as $action) {
            $simple = $this->api->handle('POST', $action, ['set_id' => 'lego/10001', 'file' => $file, 'url' => $url], self::OK, ['pictures' => $this->files([$png])], []);
            $this->assertSame(403, $simple->status, $action);
            $this->assertSame('simple_mode', $simple->data()['kind']);
        }
        $this->assertStringContainsString('pictures added by hand', (string) file_get_contents("{$this->dir}/studstash.log"));
    }

    public function testASwitchedOffSourceIsAskedAboutOneSetOnlyOnRequest(): void
    {
        $log = fn (): string => (string) @file_get_contents("{$this->dir}/studstash.log");
        $r = $this->post('download', ['set_id' => '6082']);
        $this->assertSame('not_found', $r->data()['kinds']['lego/6082']);
        $this->assertStringNotContainsString('brickinstructions', $log(), 'nothing is asked of a switched-off source without a click');

        $look = $this->post('source_look', ['set_id' => '6082', 'source' => 'brickinstructions.com']);
        $this->assertSame(['ok' => true, 'id' => 'lego/6082', 'source' => 'brickinstructions.com', 'found' => true, 'reason' => null, 'name' => 'Old Windmill', 'pdfs' => 0, 'pages' => 3], $look->data());
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/6082", 'a look downloads nothing');
        $this->assertStringContainsString('[lego/6082] looking on brickinstructions.com for this set only, on request', $log());
        $this->assertStringContainsString('[lego/6082] brickinstructions.com has 0 PDFs and 3 page scans', $log());
        $this->assertSame(['found' => false, 'reason' => 'none'], array_intersect_key($this->post('source_look', ['set_id' => '6092', 'source' => 'brickinstructions.com'])->data(), ['found' => 1, 'reason' => 1]), 'a page without scans');
        $this->assertSame(['found' => false, 'reason' => 'none'], array_intersect_key($this->post('source_look', ['set_id' => '99999', 'source' => 'brickinstructions.com'])->data(), ['found' => 1, 'reason' => 1]), 'no page');
        $this->assertSame(['found' => false, 'reason' => 'failed'], array_intersect_key($this->post('source_look', ['set_id' => '6091', 'source' => 'brickinstructions.com'])->data(), ['found' => 1, 'reason' => 1]), 'the site fails');
        $this->assertStringContainsString('[lego/6091] ERROR: brickinstructions.com: failed to fetch', $log());
        $this->assertSame(['found' => true, 'pdfs' => 1, 'pages' => 0], array_intersect_key($this->post('source_look', ['set_id' => '6081', 'source' => 'archive.org'])->data(), ['found' => 1, 'pdfs' => 1, 'pages' => 1]));
        $this->assertSame(['found' => false, 'reason' => 'none'], array_intersect_key($this->post('source_look', ['set_id' => '6086', 'source' => 'archive.org'])->data(), ['found' => 1, 'reason' => 1]), 'archive.org has no item of the set');
        foreach ([['../x', 'brickinstructions.com', 'invalid'], ['6082', 'lego.com', 'source'], ['6082', '', 'source']] as [$id, $source, $kind]) {
            $bad = $this->post('source_look', ['set_id' => $id, 'source' => $source]);
            $this->assertSame([400, $kind], [$bad->status, $bad->data()['kind']]);
        }

        // two sets at once are never fetched from a switched-off source
        $two = $this->post('download', ['set_id' => '6082, 6089', 'source' => 'brickinstructions.com', 'once' => '1']);
        $this->assertSame([400, 'source'], [$two->status, $two->data()['kind']]);
        $get = $this->post('download', ['set_id' => '6082', 'source' => 'brickinstructions.com', 'once' => '1', 'only_new' => '1']);
        $this->assertSame(200, $get->status);
        $this->assertSame(['lego/6082' => 'brickinstructions.com'], $get->data()['sources']);
        $this->assertFileExists("{$this->dir}/sets/lego/6082/scans.pdf");
        $this->assertStringContainsString('[lego/6082] asked for from brickinstructions.com for this set only', $log());
        $this->assertFalse($this->api->handle('GET', 'sources', [], [])->data()['sources']['brickinstructions.com'], 'the switch stays off');
    }

    public function testSimpleModeCannotAskASwitchedOffSource(): void
    {
        foreach ([['source_look', ['set_id' => '6082', 'source' => 'brickinstructions.com']], ['download', ['set_id' => '6082', 'source' => 'brickinstructions.com', 'once' => '1']]] as [$action, $data]) {
            $r = $this->post($action, $data, self::OK, []);
            $this->assertSame([403, 'simple_mode'], [$r->status, $r->data()['kind']], $action);
        }
        $this->assertSame(405, $this->api->handle('GET', 'source_look', ['set_id' => '6082', 'source' => 'brickinstructions.com'], self::OK, [], [Mode::COOKIE => 'advanced'])->status);
        $this->assertDirectoryDoesNotExist("{$this->dir}/sets/lego/6082");
    }

    public function testAnApiWithoutTheOfferedSourcesRefusesALook(): void
    {
        $api = new Api(new \Studstash\Library($this->dir), new \Studstash\Log("{$this->dir}/x.log"), new I18n('en'), fn () => null);
        $r = $api->handle('POST', 'source_look', ['set_id' => '6082', 'source' => 'brickinstructions.com'], self::OK);
        $this->assertSame([400, 'source'], [$r->status, $r->data()['kind']]);
    }
}
