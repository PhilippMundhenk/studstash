<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\Config;
use Studstash\HttpClient;
use Studstash\Log;
use Studstash\SetId;
use Studstash\Source;
use Studstash\SourceChain;
use Studstash\SourceException;
use Studstash\SourceResult;
use Studstash\SourceStats;

final class SourceChainTest extends TestCase
{
    private Log $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new Log("{$this->dir}/studstash.log");
    }

    /** @param array<string, string> $env */
    private function config(array $env = []): Config
    {
        $sim = SimServer::url();
        return Config::load($env + [
            'STUDSTASH_DATA_DIR' => $this->dir,
            'STUDSTASH_LEGO_BASE_URL' => $sim, 'STUDSTASH_CATALOG_PICTURES_BASE_URL' => SimServer::url() . '/fallback-sets',
            'STUDSTASH_SOURCES_ARCHIVE_ORG_BASE_URL' => $sim,
            'STUDSTASH_SOURCES_BRICKINSTRUCTIONS_BASE_URL' => $sim,
        ]);
    }

    private function chain(bool $scans = false, ?string $only = null): SourceChain
    {
        $config = $this->config($scans ? ['STUDSTASH_SOURCES_BRICKINSTRUCTIONS' => '1'] : []);
        return SourceChain::fromConfig($config, new HttpClient(5, 0), $this->log, $only) ?? $this->fail('no chain');
    }

    private function logText(): string
    {
        return (string) @file_get_contents($this->log->file);
    }

    public function testWhichSourcesAreOn(): void
    {
        $this->assertSame(['lego.com' => true, 'archive.org' => true, 'brickinstructions.com' => false, 'cobi.eu' => true], SourceChain::enabled($this->config()));
        $this->assertSame(['lego.com', 'archive.org', 'brickinstructions.com', 'cobi.eu'], SourceChain::NAMES);
        $this->assertSame('lego.com, archive.org, cobi.eu', $this->chain()->name());
        $this->assertSame('lego.com, archive.org, brickinstructions.com, cobi.eu', $this->chain(true)->name());
        $off = $this->config(['STUDSTASH_SOURCES_ARCHIVE_ORG' => '0', 'STUDSTASH_SOURCES_COBI' => '0']);
        $this->assertSame('lego.com', SourceChain::fromConfig($off, new HttpClient(5, 0))?->name());
    }

    public function testOneSourceByName(): void
    {
        $this->assertSame('archive.org', $this->chain(true, 'archive.org')->name());
        $this->assertSame('brickinstructions.com', $this->chain(true, 'brickinstructions.com')->name());
        $this->assertSame('lego.com', $this->chain(false, 'lego.com')->name());
        $http = new HttpClient(5, 0);
        $this->assertNull(SourceChain::fromConfig($this->config(), $http, null, 'brickinstructions.com'), 'off in config.json');
        $this->assertNull(SourceChain::fromConfig($this->config(), $http, null, 'nope'));
    }

    public function testFirstSourceWithInstructionsWins(): void
    {
        $found = $this->chain(true)->lookup(SetId::parse('10001'));
        $this->assertSame('lego.com', $found->source);
        $this->assertSame([], $found->tried);
        $this->assertSame('Sample Propeller Plane', $found->name);
        $this->assertSame('', $this->logText());
    }

    public function testFallsBackToArchiveOrgAndLogsWhyLegoFailed(): void
    {
        $found = $this->chain()->lookup(SetId::parse('6081'));
        $this->assertSame('archive.org', $found->source);
        $this->assertSame('LEGO 6081 Old Harbor', $found->name);
        $this->assertCount(1, $found->tried);
        $this->assertStringStartsWith('lego.com: failed to fetch instruction index', $found->tried[0]);
        $this->assertStringContainsString('[lego/6081] ERROR: lego.com: failed to fetch instruction index', $this->logText());
    }

    public function testPicturesAndNameOfAnEarlierSourceAreKept(): void
    {
        $found = $this->chain()->lookup(SetId::parse('10008'));
        $this->assertSame('archive.org', $found->source);
        $this->assertSame('Pictures Only', $found->name, 'the first name wins');
        $this->assertSame(['lego.com: no instructions on the page'], $found->tried);
        $this->assertContains(SimServer::url() . '/cdn/product-assets/product.img.pri/10008_Prod.jpg', $found->assets);
        $this->assertContains(SimServer::url() . '/download/lego-10008-pictures-only/lego-10008.pdf', $found->assets);
        $this->assertSame([SimServer::url() . '/cdn/product-assets/product.img.pri/10008_Prod.jpg'], $found->pictures);
        $this->assertStringContainsString('[lego/10008] lego.com: no instructions on the page', $this->logText());
    }

    public function testScansComeLastAndOnlyWhenSwitchedOn(): void
    {
        $found = $this->chain(true)->lookup(SetId::parse('6082'));
        $this->assertSame('brickinstructions.com', $found->source);
        $this->assertCount(3, $found->scans);
        $this->assertCount(2, $found->tried);
        $this->assertStringStartsWith('archive.org: no item with 6082', $found->tried[1]);
        $this->expectException(SourceException::class);
        $this->expectExceptionMessage('no source knows this set (lego.com: failed to fetch');
        $this->chain()->lookup(SetId::parse('6082'));
    }

    public function testEverySourceFailingInADifferentWay(): void
    {
        $found = $this->chain(true)->lookup(SetId::parse('6084'));
        $this->assertSame('brickinstructions.com', $found->source);
        $this->assertNull($found->name, 'the page only has {null}');
        $this->assertStringContainsString('lego.com: failed to fetch instruction index', $found->tried[0]);
        $this->assertStringContainsString('archive.org: search request failed (HTTP 500)', $found->tried[1]);
    }

    public function testNobodyHasInstructionsButOneKnowsTheName(): void
    {
        $found = $this->chain(true)->lookup(SetId::parse('6083'));
        $this->assertSame('Old Lighthouse', $found->name);
        $this->assertSame('lego.com', $found->source);
        $this->assertFalse($found->hasInstructions());
        $this->assertSame([], $found->scans);
        $this->assertCount(3, $found->tried, 'COBI is asked only about COBI sets');
    }

    public function testEveryLookupIsCountedPerSource(): void
    {
        $this->chain()->lookup(SetId::parse('6081'));
        $this->chain()->lookup(SetId::parse('10032'));
        $this->chain()->lookup(SetId::parse('10008'));
        $lines = array_map(fn (array $r): string => "{$r['source']} {$r['set']} {$r['result']}", SourceStats::forDataDir($this->dir)->read());
        $this->assertSame([
            'lego.com lego/6081 fail',
            'archive.org lego/6081 ok',
            'lego.com lego/10032 ok',
            'lego.com lego/10008 none',
            'archive.org lego/10008 ok',
        ], $lines);
    }

    public function testFileNamesAndExtraBookletsOfTheWinnerAreKept(): void
    {
        $found = $this->chain()->lookup(SetId::parse('10032'));
        $this->assertSame([SimServer::url() . '/pdf/10032/6000320.pdf'], $found->extras);
        $this->assertSame('6000321.png', $found->fileNames[SimServer::url() . '/products/pdf/10032/6000321.png']);
    }

    public function testCobiLookupsAreNotCountedWhileItsManualsAreOff(): void
    {
        $sim = SimServer::url();
        $cobi = ['STUDSTASH_SOURCES_COBI_SHOP_URL' => $sim, 'STUDSTASH_SOURCES_COBI_BASE_URL' => $sim, 'STUDSTASH_SOURCES_COBI_MANUALS_BASE_URL' => $sim];
        $off = SourceChain::fromConfig($this->config($cobi), new HttpClient(5, 0), $this->log) ?? $this->fail('no chain');
        $this->assertSame('Sample Tank', $off->lookup(SetId::parse('cobi/9001'))->name);
        $this->assertSame([], SourceStats::forDataDir($this->dir)->read(), 'no COBI lookup can bring instructions now');
        $on = SourceChain::fromConfig($this->config($cobi + ['STUDSTASH_SOURCES_COBI_MANUALS' => '1']), new HttpClient(5, 0), $this->log) ?? $this->fail('no chain');
        $this->assertTrue($on->lookup(SetId::parse('cobi/9001'))->hasInstructions());
        $this->assertSame(['cobi.eu cobi/9001 ok'], array_map(fn (array $r): string => "{$r['source']} {$r['set']} {$r['result']}", SourceStats::forDataDir($this->dir)->read()));
    }

    public function testNobodyKnowsTheSet(): void
    {
        foreach (['99999', 'nanoblock/NBH-1'] as $id) {
            try {
                $this->chain(true)->lookup(SetId::parse($id));
                $this->fail('no exception');
            } catch (SourceException $e) {
                $this->assertStringStartsWith('no source knows this set (', $e->getMessage());
                $this->assertFalse($e->unknown(), 'a failure (HTTP 404 of lego.com, another brand) is not "does not know"');
            }
        }
    }

    public function testLegoComsGenericPageIsNoPartialAnswer(): void
    {
        try {
            $this->chain()->lookup(SetId::parse('6093'));
            $this->fail('no exception');
        } catch (SourceException $e) {
            $this->assertTrue($e->unknown(), 'every source answered that it does not have the set');
            $this->assertStringContainsString('lego.com: does not know the set', $e->getMessage());
        }
        $this->assertStringContainsString('[lego/6093] lego.com: does not know the set', $this->logText());
        $this->assertStringNotContainsString('ERROR', $this->logText(), 'not here is no error');
        $lines = array_map(fn (array $r): string => "{$r['source']} {$r['set']} {$r['result']}", SourceStats::forDataDir($this->dir)->read());
        $this->assertSame(['lego.com lego/6093 none', 'archive.org lego/6093 none'], $lines);
        $this->assertSame('brickinstructions.com', $this->chain(true)->lookup(SetId::parse('6093'))->source);
    }

    public function testAnAnswerWithNothingAboutTheSetIsNoPartialAnswer(): void
    {
        $empty = new class implements Source {
            public function name(): string
            {
                return 'empty';
            }

            public function lookup(SetId $id): SourceResult
            {
                return new SourceResult(null, 'http://x', []);
            }
        };
        try {
            (new SourceChain([$empty], $this->log))->lookup(SetId::parse('6093'));
            $this->fail('no exception');
        } catch (SourceException $e) {
            $this->assertTrue($e->unknown());
            $this->assertSame('no source knows this set (empty: nothing about the set on the page)', $e->getMessage());
        }
    }

    public function testTheSwitchedOffSourcesThatCanBeOffered(): void
    {
        $this->assertSame(['brickinstructions.com' => 'brickinstructions'], SourceChain::offered(SourceChain::enabled($this->config())));
        $off = SourceChain::enabled($this->config(['STUDSTASH_SOURCES_ARCHIVE_ORG' => '0']));
        $this->assertSame(['archive.org' => 'archive_org', 'brickinstructions.com' => 'brickinstructions'], SourceChain::offered($off));
        $this->assertSame([], SourceChain::offered(SourceChain::enabled($this->config(['STUDSTASH_SOURCES_BRICKINSTRUCTIONS' => '1']))));
        $this->assertSame([], SourceChain::offered([]));
        $http = new HttpClient(5, 0);
        $once = SourceChain::once($this->config(), $http, $this->log, 'brickinstructions.com');
        $this->assertSame('brickinstructions.com', $once?->name(), 'also while it is switched off');
        $this->assertCount(3, $once->lookup(SetId::parse('6082'))->scans);
        $this->assertNull(SourceChain::once($this->config(), $http, $this->log, 'lego.com'));
        $this->assertNull(SourceChain::offeredSource($this->config(), $http, null, 'cobi.eu'));
        $this->assertSame('archive.org', SourceChain::offeredSource($this->config(), $http, null, 'archive.org')?->name());
    }
}
