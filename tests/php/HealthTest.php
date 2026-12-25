<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Api;
use Studstash\Config;
use Studstash\Health;
use Studstash\HealthPage;
use Studstash\I18n;
use Studstash\Library;
use Studstash\Log;
use Studstash\Mode;
use Studstash\Queue;
use Studstash\SourceCheckLog;
use Studstash\SourceStats;
use Studstash\Version;

final class HealthTest extends TestCase
{
    use CatalogFixture;

    private const PDF = "%PDF-1.4\n";
    private const ADMIN = [Mode::COOKIE => 'advanced'];
    private const OK = ['HTTP_X_STUDSTASH' => '1', 'HTTP_HOST' => 'studstash.local'];

    private function health(?string $dir = null): Health
    {
        $log = new Log("{$this->dir}/studstash.log");
        return new Health(new Library($dir ?? $this->dir, '/downloads', $log), $log, '1.2.3');
    }

    private function api(): Api
    {
        return Api::fromConfig(Config::load([
            'STUDSTASH_DATA_DIR' => $this->dir,
            'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log",
            'STUDSTASH_LEGO_BASE_URL' => SimServer::url(), 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets',
            'STUDSTASH_SOURCES_ARCHIVE_ORG_BASE_URL' => SimServer::url(),
            'STUDSTASH_HTTP_TIMEOUT' => '5',
            'STUDSTASH_HTTP_DELAY_MS' => '0',
            'STUDSTASH_QUEUE_AUTOSTART' => '0',
        ]), new I18n('en'));
    }

    /** @return array<string, array<string, mixed>> the problems by "id kind" */
    private function problems(array $report): array
    {
        $out = [];
        foreach ($report['problems'] as $p) {
            $out["{$p['id']} {$p['kind']}"] = $p;
        }
        return $out;
    }

    public function testASetMarkedAsHavingNoInstructionsOnlineIsListedApart(): void
    {
        $this->file('sets/lego/10004/set.txt', "name: Tiny Car\ninstructions_ignored: 2026-12-01\n");
        $this->file('sets/lego/10004/cover.jpg', 'x');
        $this->file('sets/lego/10005/set.txt', "name: Other Car\n");
        $this->file('sets/lego/10005/cover.jpg', 'x');
        $p = $this->problems($this->health()->report());
        $this->assertArrayHasKey('lego/10004 ignored', $p);
        $this->assertArrayNotHasKey('lego/10004 no_instructions', $p);
        $this->assertSame('Tiny Car', $p['lego/10004 ignored']['name']);
        $this->assertArrayHasKey('lego/10005 no_instructions', $p);
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log"]);
        $health = Health::fromConfig($config, new Log($config->logFile()));
        $health->measure();
        $html = HealthPage::render($health, new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => $this->fail('measured just now'));
        $this->assertStringContainsString('id="health-ignored-list"', $html);
        $this->assertStringContainsString('data-action="unignore"', $html);
        $this->assertSame(1, substr_count($html, 'data-action="ignore"'));
        $this->assertStringContainsString('Tiny Car (10004)', $html);
        $this->assertStringContainsString('href="https://rebrickable.com/sets/10005-1/"', $html);
    }

    public function testLogPage(): void
    {
        $log = new Log("{$this->dir}/studstash.log");
        $empty = HealthPage::renderLog($log, new I18n('en'), [], '7', new Mode(''));
        $this->assertStringContainsString('<h2 class="page-title">Log</h2>', $empty);
        $this->assertStringContainsString('<p class="page-intro">', $empty);
        $this->assertStringContainsString('id="log-empty"', $empty);
        $this->assertStringContainsString('<title>Log · Studstash</title>', $empty);
        $log->line('download', 'Downloaded <b>lego/10001</b>');
        $html = HealthPage::renderLog($log, new I18n('de'), [], '7', new Mode(''));
        $this->assertStringContainsString('id="log-text"', $html);
        $this->assertStringContainsString('&lt;b&gt;lego/10001&lt;/b&gt;', $html);
        $this->assertStringContainsString('href="api.php?action=log"', $html);
        $this->assertStringContainsString('<h2 class="page-title">Protokoll</h2>', $html);
    }

    public function testVersion(): void
    {
        $this->assertSame('1.2.3', Version::current(['STUDSTASH_VERSION' => ' 1.2.3 ']));
        $this->assertSame('dev', Version::current([]));
        $this->assertSame('dev', Version::current(['STUDSTASH_VERSION' => '1; rm -rf /']));
        $this->assertIsString(Version::current());
    }

    public function testPing(): void
    {
        $this->assertSame(['ok' => true, 'version' => '1.2.3', 'data' => 'ok'], $this->health()->ping());
        $this->assertSame(['ok' => false, 'version' => '1.2.3', 'data' => 'missing'], $this->health("{$this->dir}/nope")->ping());
        if (!self::isRoot()) {
            chmod($this->dir, 0555);
            $this->assertSame('read-only', $this->health()->ping()['data']);
            chmod($this->dir, 0755);
        }
    }

    public function testHealthyCollectionHasNoProblems(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: Tiny Car\ninstruction: a.pdf\ncatalog: 10002-1\n");
        $this->file('sets/lego/10002/a.pdf', self::PDF);
        $this->file('sets/lego/10002/a.png', 'png');
        $this->file('sets/custom/mine/set.txt', "name: Mine\n");
        $this->file('sets/custom/mine/mine.pdf', self::PDF);
        $report = $this->health()->report();
        $this->assertSame([], $report['problems']);
        $this->assertSame(2, $report['data']['sets']);
        $this->assertSame('ok', $report['data']['status']);
        $this->assertGreaterThan(0, $report['data']['bytes']);
        $this->assertSame('1.2.3', $report['version']);
        $this->assertSame(1, $report['catalog']['sets']['matched']);
        $this->assertNull($report['source_check']);
        $this->assertNull($report['catalog']['date']);
        $this->assertSame([], $report['log']);
        $this->assertSame('lego/10002', $report['data']['largest'][0]['id']);
    }

    public function testEveryKindOfProblem(): void
    {
        $this->file('sets/lego/10001/set.txt', "name: Empty pdf\ninstruction: a.pdf\n");
        $this->file('sets/lego/10001/a.pdf', '');
        $this->file('sets/lego/10002/set.txt', "name: Listed file missing\ninstruction: gone.pdf\ninstruction: ok.pdf\ncatalog: ambiguous 375-1\n");
        $this->file('sets/lego/10002/ok.pdf', self::PDF);
        $this->file('sets/lego/10003/set.txt', "name: Not a pdf\n");
        $this->file('sets/lego/10003/x.pdf', 'GIF89a');
        $this->file('sets/lego/10004/set.txt', "name: Retired\ncatalog: none\n");
        $this->file('sets/lego/10004/10004_Prod.png', 'png');
        $this->file('sets/lego/10005/.hidden', 'only a hidden file');
        $this->file('sets/lego/10006/notes.txt', 'junk');
        $this->file('sets/custom/nosettxt/a.pdf', self::PDF);
        $this->file('sets/lego/not-a-number/set.txt', 'x');
        $this->file('7696/7696.pdf', self::PDF);
        $this->file('7696/7696_Prod.png', 'png');
        $this->file('sets/lego/7696/set.txt', "name: shadows the legacy folder\n");
        $this->file('6080/6080.pdf', self::PDF);
        $this->file('sets/lego/.tmp-1/x', 'hidden folders are skipped');
        $p = $this->problems($this->health()->report());
        $this->assertEqualsCanonicalizing(['lego/10001 broken', 'lego/10002 broken', 'lego/10003 broken', 'lego/10004 no_instructions', 'lego/10005 empty', 'lego/10006 broken', 'custom/nosettxt broken', 'lego/not-a-number invalid_name', 'lego/7696 no_instructions'], array_keys($p));
        $this->assertSame('a.pdf', $p['lego/10001 broken']['detail']);
        $this->assertSame('gone.pdf', $p['lego/10002 broken']['detail']);
        $this->assertSame('x.pdf', $p['lego/10003 broken']['detail']);
        $this->assertTrue($p['lego/10001 broken']['repairable']);
        $this->assertTrue($p['lego/10004 no_instructions']['repairable']);
        $this->assertTrue($p['lego/10005 empty']['repairable']);
        $this->assertSame('set.txt', $p['lego/10006 broken']['detail']);
        $this->assertFalse($p['custom/nosettxt broken']['repairable'], 'no online source for other brands');
        $this->assertFalse($p['lego/not-a-number invalid_name']['repairable']);
        $report = $this->health()->report();
        $this->assertSame(['matched' => 0, 'ambiguous' => 1, 'unknown' => 1, 'pending' => 4], $report['catalog']['sets']);
        // problems come sorted by kind
        $kinds = array_column($report['problems'], 'kind');
        $this->assertSame('empty', $kinds[0]);
    }

    public function testBrokenFilesAndRemoval(): void
    {
        $dir = $this->dir . '/sets/lego/10001';
        $this->file('sets/lego/10001/set.txt', '');
        $this->file('sets/lego/10001/empty.pdf', '');
        $this->file('sets/lego/10001/fake.pdf', 'nope');
        $this->file('sets/lego/10001/good.pdf', self::PDF);
        $this->file('sets/lego/10001/zero.jpg', '');
        $this->file('sets/lego/10001/name.txt', '');
        @symlink("$dir/good.pdf", "$dir/link.pdf");
        $files = ['set.txt', 'empty.pdf', 'fake.pdf', 'good.pdf', 'zero.jpg', 'name.txt', 'link.pdf'];
        $this->assertSame(['empty.pdf', 'fake.pdf', 'zero.jpg'], Health::brokenFiles($dir, $files));
        $health = $this->health();
        $this->assertSame(3, $health->removeBroken(\Studstash\SetId::parse('10001') ?? $this->fail()));
        $this->assertFileDoesNotExist("$dir/empty.pdf");
        $this->assertFileExists("$dir/good.pdf");
        $this->assertFileExists("$dir/name.txt", 'empty text files are not touched');
        $this->assertStringContainsString('repair: removed the broken file fake.pdf', (string) file_get_contents("{$this->dir}/studstash.log"));
        $this->assertSame(0, $health->removeBroken(\Studstash\SetId::parse('10999') ?? $this->fail()));
    }

    public function testSourceCheckLog(): void
    {
        $log = SourceCheckLog::forDataDir($this->dir);
        $this->assertNull($log->read());
        $this->assertTrue($log->write([
            ['source' => 'lego.com', 'set' => '10001', 'label' => 'plane', 'ok' => true, 'problems' => []],
            ['source' => 'archive.org', 'set' => '6080', 'label' => '', 'ok' => false, "problems" => ["no name\tfound", 'first PDF is not a PDF']],
        ], 1796500000));
        $read = $log->read();
        $this->assertSame('2026-12-05T19:46:40Z', $read['checked']);
        $this->assertCount(2, $read['results']);
        $this->assertTrue($read['results'][0]['ok']);
        $this->assertSame(['no name found', 'first PDF is not a PDF'], $read['results'][1]['problems']);
        $this->file('source-check.txt', "garbage\n");
        $this->assertNull($log->read());
        $this->file('source-check.txt', "checked: 2026-01-01T00:00:00Z\nbad line\nok\tlego.com\t1\n");
        $this->assertCount(1, $log->read()['results']);
    }

    public function testAWarningWhenEveryLookupOfASourceFailedLately(): void
    {
        $stats = SourceStats::forDataDir($this->dir);
        $stats->record('lego.com', 'lego/90001', 'ok', time() - 20 * 86400);
        $stats->record('lego.com', 'lego/90002', 'none', time() - 3600);
        $stats->record('lego.com', 'lego/90003', 'fail', time() - 60);
        $log = new Log("{$this->dir}/studstash.log");
        $this->assertSame([], (new Health(new Library($this->dir, '/downloads', $log), $log, '1.2.3', warnDays: 0))->report(false)['source_warnings']);
        $health = new Health(new Library($this->dir, '/downloads', $log), $log, '1.2.3', warnDays: 7);
        $this->assertSame([['source' => 'lego.com', 'sets' => 2, 'days' => 7, 'last_ok' => gmdate('Y-m-d', time() - 20 * 86400)]], $health->report(false)['source_warnings']);

        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log"]);
        $this->assertSame(7, $config->get('sources', 'warn_days'));
        $html = HealthPage::render(Health::fromConfig($config, $log), new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => true);
        $this->assertStringContainsString('class="health-warning" role="alert" data-source="lego.com"', $html);
        $this->assertStringContainsString('lego.com found no instructions for any of the 2 sets looked up in the last 7 days.', $html);
        $this->assertStringContainsString('It last found instructions on ' . gmdate('Y-m-d', time() - 20 * 86400) . '.', $html);

        $off = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log", 'STUDSTASH_SOURCES_WARN_DAYS' => '0']);
        $html = HealthPage::render(Health::fromConfig($off, $log), new I18n('en'), self::ADMIN, '7', Mode::fromConfig($off), fn (): bool => true);
        $this->assertStringNotContainsString('health-warning', $html);

        $stats->record('archive.org', 'lego/1', 'fail', time());
        $stats->record('archive.org', 'lego/2', 'fail', time());
        $html = HealthPage::render(Health::fromConfig($config, $log), new I18n('de'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => true);
        $this->assertStringContainsString('data-source="archive.org"', $html);
        $this->assertSame(1, preg_match('#<p class="health-warning" role="alert" data-source="archive.org">(.*?)</p>#s', $html, $m));
        $this->assertStringContainsString('archive.org hat für keines der 2 Sets', $m[1]);
        $this->assertStringNotContainsString('Zuletzt', $m[1], 'never worked: no last date');
    }

    public function testReportWithBackfillCatalogAndSourceCheck(): void
    {
        $this->installCatalog();
        $this->file('sets/lego/375/set.txt', "name: Castle\ninstruction: a.pdf\n");
        $this->file('sets/lego/375/a.pdf', self::PDF);
        SourceCheckLog::forDataDir($this->dir)->write([['source' => 'lego.com', 'set' => '10001', 'label' => '', 'ok' => true, 'problems' => []]]);
        $this->file('studstash.log', "[x] [a] one\n[x] [a] two\n");
        $r = $this->api()->handle('GET', 'status', [], [], [], self::ADMIN)->data();
        $this->assertTrue($r['ok']);
        $this->assertSame(self::CATALOG_DATE, $r['catalog']['date']);
        $this->assertSame(['lego/375 variant'], array_keys($this->problems($r)));
        $this->assertFalse($this->problems($r)['lego/375 variant']['repairable']);
        $this->assertSame(['done' => 0, 'missing' => 0, 'error' => 0], $r['backfill']['counts']);
        $this->assertFalse($r['backfill']['running']);
        $this->assertSame('lego.com', $r['source_check']['results'][0]['source']);
        $this->assertContains('[x] [a] two', $r['log']);
        $this->assertNotNull($r['data']['free']);
    }

    public function testApiHealthAndStatusModes(): void
    {
        $api = $this->api();
        $ping = $api->handle('GET', 'health', [], []);
        $this->assertSame(200, $ping->status);
        $this->assertTrue($ping->data()['ok']);
        $this->assertSame('ok', $ping->data()['data']);
        $simple = $api->handle('GET', 'status', [], []);
        $this->assertSame(403, $simple->status);
        $this->assertSame('simple_mode', $simple->data()['kind']);
        $this->assertSame(403, $api->handle('POST', 'repair', ['set_id' => '10002'], self::OK)->status);
        $gone = Api::fromConfig(Config::load(['STUDSTASH_DATA_DIR' => "{$this->dir}/missing", 'STUDSTASH_LOG_FILE' => "{$this->dir}/x.log"]), new I18n('en'));
        $this->assertSame(503, $gone->handle('GET', 'health', [], [])->status);
    }

    public function testCheckAgainNowAndTheListOfSetsWithoutInstructions(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: <b>Tiny</b>\ninstructions_missing: 2026-12-10\n");
        $api = $this->api();
        $post = fn (string $id, array $cookie = self::ADMIN): array => [($r = $api->handle('POST', 'recheck', ['set_id' => $id], self::OK, [], $cookie))->status, $r->data()];
        $this->assertSame([200, ['ok' => true]], $post('10002'));
        $jobs = (new Queue($this->dir))->all();
        $this->assertSame([['lego/10002', 'recheck']], array_map(fn (array $j): array => [$j['set'], $j['origin']], $jobs));
        $this->assertSame(403, $post('10002', [])[0], 'simple mode');
        $this->assertSame([400, 'Set not found: 10009'], [$post('10009')[0], $post('10009')[1]['error']]);
        $this->assertStringContainsString('[api] recheck 10002 queued', (string) file_get_contents("{$this->dir}/studstash.log"));

        $report = $api->handle('GET', 'status', [], [], [], self::ADMIN)->data();
        $this->assertSame(['lego/10002'], array_column($report['recheck'], 'id'));
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log", 'STUDSTASH_QUEUE_AUTOSTART' => '0']);
        $html = HealthPage::render(Health::fromConfig($config, new Log($config->logFile())), new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => true);
        $this->assertStringContainsString('<h3 id="health-recheck" class="section-title">Sets without instructions</h3>', $html);
        $this->assertStringContainsString('&lt;b&gt;Tiny&lt;/b&gt; (10002)', $html);
        $this->assertStringContainsString('last checked ' . gmdate('Y-m-d') . ', next check ', $html);
        $this->assertStringContainsString('<button class="btn health-recheck" type="button" data-id="lego/10002">Check again now</button>', $html);
        $this->assertStringContainsString('"recheck.queued":"Added to the downloads', $html);

        $off = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log", 'STUDSTASH_RECHECK_ENABLED' => '0']);
        $offApi = Api::fromConfig($off, new I18n('en'));
        $r = $offApi->handle('POST', 'recheck', ['set_id' => '10002'], self::OK, [], self::ADMIN);
        $this->assertSame([409, 'off'], [$r->status, $r->data()['kind']]);
        $this->assertNull($offApi->handle('GET', 'status', [], [], [], self::ADMIN)->data()['recheck']);
        $this->assertStringContainsString('id="health-recheck-off"', HealthPage::render(Health::fromConfig($off, new Log($off->logFile())), new I18n('en'), self::ADMIN, '7', Mode::fromConfig($off), fn (): bool => true));

        $this->file('recheck.tsv', '');
        $this->assertStringContainsString('id="health-recheck-none"', HealthPage::render(Health::fromConfig($config, new Log($config->logFile())), new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => true));
    }

    public function testRepairRefusalsAndFailure(): void
    {
        $api = $this->api();
        $post = function (string $id) use ($api): array {
            $r = $api->handle('POST', 'repair', ['set_id' => $id], self::OK, [], self::ADMIN);
            return [$r->status, $r->data()];
        };
        $this->assertSame(400, $post('../etc')[0]);
        $this->assertSame(400, $post('10002')[0], 'a set that is not there');
        $this->file('sets/custom/mine/set.txt', "name: Mine\n");
        [$status, $data] = $post('custom/mine');
        $this->assertSame([400, 'no_source'], [$status, $data['kind']]);
        $this->file('sets/lego/10004/set.txt', "name: Retired\n");
        $this->file('sets/lego/10004/bad.pdf', '');
        [$status] = $post('10004');
        $this->assertSame(200, $status, 'the retired set is kept without instructions, nothing to repair but no error');
        $this->file('sets/lego/99999/set.txt', "name: Unknown to the sources\n");
        $this->assertSame(500, $post('99999')[0]);
    }

    public function testRepairDownloadsAgain(): void
    {
        $this->file('sets/lego/10002/set.txt', "name: My own name\ninstruction: 6000011.pdf\n");
        $this->file('sets/lego/10002/6000011.pdf', '');
        $api = $this->api();
        $r = $api->handle('POST', 'repair', ['set_id' => '10002'], self::OK, [], self::ADMIN);
        $this->assertSame(200, $r->status, $r->body);
        $this->assertStringStartsWith('%PDF', (string) file_get_contents("{$this->dir}/sets/lego/10002/6000011.pdf"));
        $this->assertStringContainsString('name: My own name', (string) file_get_contents("{$this->dir}/sets/lego/10002/set.txt"));
        $this->assertSame([], $this->problems($this->health()->report()));
        $this->assertStringContainsString('repair lego/10002: 1 broken files removed', (string) file_get_contents("{$this->dir}/studstash.log"));
    }

    public function testTheStatusPageSaysWhenCobiManualsMayBeBack(): void
    {
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log", 'STUDSTASH_QUEUE_AUTOSTART' => '0']);
        $render = fn (Config $c): string => HealthPage::render(Health::fromConfig($c, new Log($c->logFile())), new I18n('en'), self::ADMIN, '7', Mode::fromConfig($c), fn (): bool => true);
        $this->assertStringNotContainsString('health-cobi-manuals', $render($config), 'nothing found yet');
        $this->file('cobi-manuals-probe.txt', "checked: 2027-01-03T05:37:00Z\nnext: 2027-02-02T05:37:00Z\nfound: yes\nwhere: https://cobi.com/service\n");
        $html = $render($config);
        $this->assertStringContainsString('<p class="health-warning" id="health-cobi-manuals" role="status">COBI manuals may be back online: https://cobi.com/service (found 2027-01-03 05:37).', $html);
        $this->assertTrue($this->api()->handle('GET', 'status', [], [], [], self::ADMIN)->data()['cobi_manuals']['found']);
        $on = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log", 'STUDSTASH_SOURCES_COBI_MANUALS' => '1']);
        $this->assertStringNotContainsString('health-cobi-manuals', $render($on), 'switched on already');
        $this->assertNull(Health::cobiProbe($on, new Log($on->logFile())));
    }

    public function testPage(): void
    {
        $this->file('sets/lego/10004/set.txt', "name: <b>Retired</b>\n");
        $this->file('sets/lego/10004/10004_Prod.png', 'png');
        $this->file('studstash.log', "[x] [a] <script>alert(1)</script>\n");
        SourceCheckLog::forDataDir($this->dir)->write([['source' => 'lego.com', 'set' => '10001', 'label' => '', 'ok' => false, 'problems' => ['<i>bad</i>']]]);
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log"]);
        $health = Health::fromConfig($config, new Log($config->logFile()));
        $health->measure();
        $html = HealthPage::render($health, new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => $this->fail('measured just now'));
        $this->assertStringContainsString('<title>Status · Studstash</title>', $html);
        $this->assertStringContainsString('data-id="lego/10004" data-kind="no_instructions"', $html);
        $this->assertStringContainsString('class="btn health-repair"', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;i&gt;bad&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('<script src="js/health.js?v=7"></script>', $html);
        $this->assertStringContainsString('href="status.php"', $html, 'footer link in advanced mode');
        $simple = HealthPage::render($health, new I18n('de'), [], '7', Mode::fromConfig($config));
        $this->assertStringContainsString('id="health-simple"', $simple);
        $this->assertStringNotContainsString($this->dir, $simple, 'no paths in simple mode');
        $this->assertStringNotContainsString('href="status.php"', $simple);
    }

    public function testPageWithNothingToReportAndHintsForTheRest(): void
    {
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/none.log"]);
        $render = function () use ($config): string {
            $health = Health::fromConfig($config, new Log($config->logFile()));
            $health->measure();
            return HealthPage::render($health, new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => false);
        };
        $html = $render();
        $this->assertStringContainsString('id="health-no-problems"', $html);
        $this->assertStringContainsString('id="health-source-never"', $html);
        $this->assertStringContainsString('id="health-log-empty"', $html);
        $this->assertStringNotContainsString('id="health-problems-list"', $html);
        $this->installCatalog();
        $this->file('sets/lego/375/set.txt', "name: Castle\ninstruction: a.pdf\n");
        $this->file('sets/lego/375/a.pdf', self::PDF);
        $this->file('sets/custom/nosettxt/a.pdf', self::PDF);
        $html = $render();
        $this->assertStringContainsString('Several variants, choose one in the add dialog', $html);
        $this->assertStringContainsString('This brand has no online source.', $html);
        $this->assertStringNotContainsString('class="btn health-repair"', $html);
        $this->assertStringContainsString('2026-12-05 07:12', $html, 'the catalog time as people read it (#157)');
    }

    public function testScriptKeysAreTranslated(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/js/health.js');
        preg_match_all("/tr\\('([a-z_.]+)'/", $script, $m);
        foreach (array_unique($m[1]) as $key) {
            if (!str_ends_with($key, '.')) {
                $this->assertContains($key, HealthPage::JS_KEYS, "$key used in health.js");
            }
        }
        $i18n = new I18n('en');
        foreach (HealthPage::JS_KEYS as $key) {
            $this->assertNotSame($key, $i18n->t($key));
        }
    }

    /** #123: the page shows the last measurement at once and has a new one made in the background */
    public function testTheSlowPartIsMeasuredInTheBackground(): void
    {
        $this->file('sets/lego/10001/set.txt', "name: Plane\n");
        $config = Config::load(['STUDSTASH_DATA_DIR' => $this->dir, 'STUDSTASH_LOG_FILE' => "{$this->dir}/studstash.log"]);
        $health = Health::fromConfig($config, new Log($config->logFile()));
        $quick = $health->report(false);
        $this->assertSame([null, null, null, null], [$quick['measured'], $quick['problems'], $quick['data']['bytes'], $quick['catalog']['sets']]);
        $this->assertTrue($health->stale());
        $this->assertFalse($health->measuring());
        $spawned = 0;
        $html = HealthPage::render($health, new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), function () use (&$spawned): bool {
            $spawned++;
            return true;
        });
        $this->assertSame(1, $spawned);
        $this->assertStringContainsString('data-measuring="1"', $html);
        $this->assertStringContainsString('Disk use and problems are not measured yet.', $html);
        $this->assertStringContainsString('id="health-problems-pending"', $html);

        $measured = $health->measure();
        $this->assertFileExists("{$this->dir}/cache/status.json");
        $this->assertFalse($health->stale());
        $this->assertSame($measured['measured'], $health->report(false)['measured']);
        $this->assertSame(1, $health->report(false)['data']['sets']);
        $html = HealthPage::render($health, new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => $this->fail('nothing changed'));
        $this->assertStringContainsString('data-measuring="0"', $html);
        $this->assertStringContainsString('Disk use and problems as measured at ' . $measured['measured'], $html);
        // old, or a set folder changed: measured again
        $this->assertTrue($health->stale(time() + Health::MEASURE_AGE + 1));
        $this->file('sets/lego/10002/set.txt', "name: Car\n");
        $this->assertTrue($health->stale());
        // a measurement that runs is not started twice: the last one is answered
        $lock = \Studstash\Lock::acquire($this->dir, 'status-measure', false);
        $this->assertTrue($health->measuring());
        $this->assertSame($measured['measured'], $health->measure()['measured']);
        $html = HealthPage::render($health, new I18n('en'), self::ADMIN, '7', Mode::fromConfig($config), fn (): bool => $this->fail('one runs already'));
        $this->assertStringContainsString('data-measuring="1"', $html);
        // the script's question
        $api = Api::fromConfig($config, new I18n('en'));
        $this->assertSame(['ok' => true, 'measured' => $measured['measured'], 'run' => $measured['run'], 'measuring' => true], $api->handle('GET', 'status', ['measured' => '1'], [], [], self::ADMIN)->data());
        $lock?->release();
        // a broken cache file counts as no measurement
        file_put_contents("{$this->dir}/cache/status.json", 'x');
        $this->assertNull($health->measured());
    }

    public function testSpawnMeasureWritesTheCache(): void
    {
        $this->file('sets/lego/10001/set.txt', "name: Plane\n");
        putenv('STUDSTASH_LOG_FILE=' . $this->dir . '/spawn.log');
        try {
            $this->assertTrue(Health::spawnMeasure($this->dir));
            for ($i = 0; $i < 100 && !is_file("{$this->dir}/cache/status.json"); $i++) {
                usleep(100000);
            }
        } finally {
            putenv('STUDSTASH_LOG_FILE');
        }
        $this->assertFileExists("{$this->dir}/cache/status.json");
    }
}
