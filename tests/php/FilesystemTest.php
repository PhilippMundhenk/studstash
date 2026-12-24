<?php

declare(strict_types=1);

namespace Studstash\Tests;

use Studstash\AtomicFile;
use Studstash\Files;
use Studstash\Lock;
use Studstash\Log;

final class FilesystemTest extends TestCase
{
    public function testAtomicWriteReplacesTheFileAndLeavesNoTemporaryFiles(): void
    {
        $path = $this->file('a.txt', 'old');
        $this->assertTrue(AtomicFile::write($path, 'new'));
        $this->assertSame('new', file_get_contents($path));
        $this->assertSame(['.', '..', 'a.txt'], scandir($this->dir));
    }

    public function testAtomicWriteFailures(): void
    {
        $this->assertFalse(AtomicFile::write("{$this->dir}/missing/a.txt", 'x'));
        mkdir("{$this->dir}/isdir");
        $this->file('isdir/inner', 'x');
        $this->assertFalse(AtomicFile::write("{$this->dir}/isdir", 'x'));
        $this->assertSame(['.', '..', 'isdir'], scandir($this->dir));
    }

    public function testLockCreatesItsFolderAndCanBeReleasedTwice(): void
    {
        $lock = Lock::acquire($this->dir, 'sets/lego/1');
        $this->assertNotNull($lock);
        $this->assertFileExists("{$this->dir}/locks/sets/lego/1.lock");
        $lock->release();
        $lock->release();
        $this->assertNotNull(Lock::acquire($this->dir, 'sets/lego/1'));
    }

    public function testLockFailures(): void
    {
        $this->file('locks', 'a file, not a folder');
        $this->assertNull(Lock::acquire($this->dir, 'x/y'));
        unlink("{$this->dir}/locks");
        mkdir("{$this->dir}/locks/z.lock", 0777, true);
        $this->assertNull(Lock::acquire($this->dir, 'z'));
    }

    public function testLogAppendsLinesAndTails(): void
    {
        $log = new Log("{$this->dir}/s.log");
        $this->assertNull($log->tail());
        $log->line('lego/1', 'hello');
        $log->line('lego/1', 'world');
        $this->assertMatchesRegularExpression('/^\[\d{4}-\d\d-\d\dT[\d:]{8}Z\] \[lego\/1\] hello\n.*world\n$/s', (string) $log->tail());
        $this->assertSame("... (truncated) ...\n", substr((string) $log->tail(40), 0, 20));
        $this->assertStringEndsWith("world\n", (string) $log->tail(40));
    }

    public function testLogFallsBackToErrorLog(): void
    {
        $previous = ini_set('error_log', "{$this->dir}/php-errors.log");
        (new Log("{$this->dir}/missing/s.log"))->line('x', 'lost');
        ini_set('error_log', (string) $previous);
        $this->assertStringContainsString('[studstash] [', (string) file_get_contents("{$this->dir}/php-errors.log"));
    }

    public function testLogToStdout(): void
    {
        $this->expectOutputRegex('/\[migrate\] to stdout/');
        (new Log('php://output'))->line('migrate', 'to stdout');
    }

    public function testListSkipsHiddenFilesFoldersAndEaDir(): void
    {
        $this->file('a.pdf');
        $this->file('.hidden');
        $this->file('@eaDir/x');
        $this->file('sub/b.pdf');
        $this->assertSame(['a.pdf'], Files::list($this->dir));
        $this->assertSame([], Files::list("{$this->dir}/missing"));
    }

    public function testMainImagePreferenceOrder(): void
    {
        $this->assertSame('31099_Prod.jpg', Files::mainImage(['31099_Box1_v39.jpg', 'x_Prod.png', '31099_Prod.jpg'], '31099'));
        $this->assertSame('x_Prod.png', Files::mainImage(['31099_Box1_v39.jpg', 'x_Prod.png'], '31099'));
        $this->assertSame('xProdY.jpeg', Files::mainImage(['xProdY.jpeg', 'a_WEB_PRI.png'], '1'));
        $this->assertSame('a_WEB_PRI.png', Files::mainImage(['a_WEB_PRI.png'], '1'));
        $this->assertSame('31099_Box1_v39.jpg', Files::mainImage(['31099_Box1_v39.jpg', 'Prod.pdf'], '31099'));
        $this->assertNull(Files::mainImage(['6308552.png', 'a.pdf'], '31099'));
        // lego.com's set picture since #211, sometimes with a LEGO_ prefix
        $this->assertSame('LEGO_42115_Box1_v29_1488.png', Files::mainImage(['6392474.png', 'LEGO_42115_Box1_v29_1488.png'], '42115'));
    }

    public function testPdfsAreSortedNaturallyAndPairedWithThumbnails(): void
    {
        $files = ['6309236.pdf', '6308553.PDF', '6308552.pdf', '6308552.png', '6308553.jpg', 'x.jpeg', 'x.pdf'];
        $this->assertSame(['6308552.pdf', '6308553.PDF', '6309236.pdf', 'x.pdf'], Files::pdfs($files));
        $this->assertSame('6308552.png', Files::thumb($files, '6308552.pdf'));
        $this->assertSame('6308553.jpg', Files::thumb($files, '6308553.PDF'));
        $this->assertSame('x.jpeg', Files::thumb($files, 'x.pdf'));
        $this->assertNull(Files::thumb($files, '6309236.pdf'));
    }

    public function testRemoveTreeDoesNotFollowSymbolicLinks(): void
    {
        $outside = $this->file('outside/keep.txt', 'x');
        $this->file('set/a/b.pdf');
        symlink(dirname($outside), "{$this->dir}/set/link");
        $this->assertTrue(Files::removeTree("{$this->dir}/set"));
        $this->assertDirectoryDoesNotExist("{$this->dir}/set");
        $this->assertFileExists($outside);
        $this->assertFalse(Files::removeTree("{$this->dir}/missing"));
    }
}
