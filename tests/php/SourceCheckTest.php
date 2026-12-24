<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\ArchiveOrgSource;
use Studstash\BrickInstructionsSource;
use Studstash\HttpClient;
use Studstash\LegoSource;
use Studstash\SetId;
use Studstash\Source;
use Studstash\SourceCheck;
use Studstash\SourceResult;

final class SourceCheckTest extends TestCase
{
    private function check(): SourceCheck
    {
        $http = new HttpClient(5, 0);
        $sim = SimServer::url();
        return new SourceCheck([
            'lego.com' => new LegoSource($http, $sim),
            'archive.org' => new ArchiveOrgSource($http, $sim),
            'brickinstructions.com' => new BrickInstructionsSource($http, $sim, 0),
            'broken' => new class () implements Source {
                public function name(): string
                {
                    return 'broken';
                }

                public function lookup(SetId $id): SourceResult
                {
                    return new SourceResult('Unreachable', 'x', ['http://127.0.0.1:9/a.pdf']);
                }
            },
        ], $http);
    }

    /** @return list<string> the problems of one reference */
    private function problems(array $reference): array
    {
        return $this->check()->run([$reference])[0]['problems'];
    }

    public function testGoodReferencesPass(): void
    {
        $results = $this->check()->run([
            ['source' => 'lego.com', 'set' => '10001', 'label' => 'modern', 'min_pdfs' => 3, 'min_images' => 2],
            ['source' => 'archive.org', 'set' => '6081', 'min_pdfs' => 1],
            ['source' => 'brickinstructions.com', 'set' => '6082', 'min_scans' => 3],
            ['source' => 'lego.com', 'set' => '10004', 'label' => 'retired'],
            ['source' => 'brickinstructions.com', 'set' => '6084', 'name' => false, 'min_scans' => 2],
        ]);
        $this->assertSame([true, true, true, true, true], array_column($results, 'ok'));
        $this->assertSame(['source' => 'lego.com', 'set' => '10001', 'label' => 'modern', 'ok' => true, 'problems' => []], $results[0]);
        $this->assertSame('', $results[1]['label']);
    }

    public function testAChangedPageIsReported(): void
    {
        $this->assertSame(['0 pdfs found, at least 1 expected'], $this->problems(['source' => 'lego.com', 'set' => '10004', 'min_pdfs' => 1]));
        $this->assertSame(['no name found'], $this->problems(['source' => 'brickinstructions.com', 'set' => '6084']));
        $this->assertSame(['2 scans found, at least 5 expected'], $this->problems(['source' => 'brickinstructions.com', 'set' => '6084', 'name' => false, 'min_scans' => 5]));
        $this->assertSame(['1 images found, at least 2 expected'], $this->problems(['source' => 'lego.com', 'set' => '10002', 'min_images' => 2]));
        $this->assertStringStartsWith('lookup failed: failed to fetch instruction index', $this->problems(['source' => 'lego.com', 'set' => '99999'])[0]);
    }

    public function testFilesThatAreNotWhatTheyClaimAreReported(): void
    {
        $this->assertSame(['first PDF ' . SimServer::url() . '/cdn/product-assets/product.bi.core.pdf/6000071.pdf: HTTP 404'], $this->problems(['source' => 'lego.com', 'set' => '10007']));
        $this->assertSame(['first scan ' . SimServer::url() . '/instructions/06000/6090/001.jpg is not a real file of its kind'], $this->problems(['source' => 'brickinstructions.com', 'set' => '6090']));
        $this->assertMatchesRegularExpression('#^first PDF http://127.0.0.1:9/a.pdf: .+#', $this->problems(['source' => 'broken', 'set' => '1'])[0]);
    }

    public function testSomethingExpectedUnavailableNeverFails(): void
    {
        $results = $this->check()->run([
            ['source' => 'lego.com', 'set' => '99999', 'label' => 'gone', 'min_pdfs' => 1, 'unavailable' => true],
            ['source' => 'lego.com', 'set' => '10001', 'label' => 'back', 'min_pdfs' => 3, 'unavailable' => true],
        ]);
        $this->assertSame([true, true], array_column($results, 'ok'));
        $this->assertSame([[], []], array_column($results, 'problems'));
        $this->assertStringStartsWith('expected unavailable (lookup failed: failed to fetch instruction index', $results[0]['note']);
        $this->assertSame('available again', $results[1]['note']);
        $this->assertStringContainsString("ok    lego.com 10001 (back) — available again\n", SourceCheck::report($results));
    }

    public function testBadReferences(): void
    {
        $this->assertSame(['the reference names an unknown source or an invalid set'], $this->problems(['source' => 'nowhere', 'set' => '1']));
        $this->assertSame(['the reference names an unknown source or an invalid set'], $this->problems(['source' => 'lego.com', 'set' => '../x']));
    }

    public function testReport(): void
    {
        $text = SourceCheck::report([
            ['source' => 'lego.com', 'set' => '1', 'label' => 'a', 'ok' => true, 'problems' => []],
            ['source' => 'archive.org', 'set' => '2', 'label' => '', 'ok' => false, 'problems' => ['no name found', 'x']],
        ]);
        $this->assertSame("ok    lego.com 1 (a)\nFAIL  archive.org 2\n      - no name found\n      - x\n", $text);
    }
}
