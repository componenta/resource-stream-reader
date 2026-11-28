<?php

declare(strict_types=1);

use Componenta\Stdlib\ResourceStreamReader as Reader;
use Componenta\Stdlib\ResourceStreamReadMode as Mode;
use PhpBench\Attributes as Bench;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
final class ResourceStreamReaderBench
{
    private mixed $stream;

    public function setUp(): void
    {
        $this->stream = fopen('php://memory', 'w+b');
        fwrite($this->stream, str_repeat(str_repeat('a', 1023) . "\n", 1024));
        rewind($this->stream);
    }

    public function tearDown(): void { fclose($this->stream); }
    public function benchRead(): void { Reader::read($this->stream, 1048576); }
    public function benchNative(): void { rewind($this->stream); stream_get_contents($this->stream); rewind($this->stream); }
    public function benchPrefix(): void { Reader::readPrefix($this->stream, 1024); }
    public function benchRange(): void { Reader::readRange($this->stream, 500000, 8192); }
    public function benchTail(): void { Reader::readTail($this->stream, 8192); }
    public function benchChunks(): void { foreach (Reader::readChunks($this->stream) as $chunk) strlen($chunk); }
    public function benchSmallChunks(): void { foreach (Reader::readChunks($this->stream, 1024) as $chunk) strlen($chunk); }
    public function benchReadAhead(): void { foreach (Reader::readChunks($this->stream, 1024, readAhead: true) as $chunk) strlen($chunk); }
    public function benchLines(): void { foreach (Reader::readLines($this->stream, maxLineBytes: 1024) as $line) strlen($line); }
}
