<?php

declare(strict_types=1);

use Componenta\Stdlib\ResourceStreamReader as Reader;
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
        $line = str_repeat('a', 1023) . "\n";
        $content = str_repeat($line, 1024);
        try {
            if (fwrite($this->stream, $content) !== strlen($content) || !rewind($this->stream)) {
                throw new RuntimeException('Benchmark input could not be written.');
            }
            if (stream_get_contents($this->stream) !== $content || !rewind($this->stream)) {
                throw new RuntimeException('Native benchmark read did not return the fixture.');
            }

            $this->verify('read', Reader::read($this->stream, 1048576), $content);
            $this->verify('prefix', Reader::readPrefix($this->stream, 1024), $line);
            $this->verify('range', Reader::readRange($this->stream, 500000, 8192), substr($content, 500000, 8192));
            $this->verify('tail', Reader::readTail($this->stream, 8192), substr($content, -8192));
            $this->verify('chunks', iterator_to_array(Reader::readChunks($this->stream), false), str_split($content, 65536));
            $lines = array_fill(0, 1024, $line);
            $this->verify('small chunks', iterator_to_array(Reader::readChunks($this->stream, 1024), false), $lines);
            $this->verify('read ahead', iterator_to_array(Reader::readChunks($this->stream, 1024, readAhead: true), false), $lines);
            $this->verify('lines', iterator_to_array(Reader::readLines($this->stream, maxLineBytes: 1024), false), $lines);
        } catch (Throwable $failure) {
            fclose($this->stream);
            throw $failure;
        }
    }

    private function verify(string $subject, string|array $actual, string|array $expected): void
    {
        if ($actual !== $expected || ftell($this->stream) !== 0) {
            throw new RuntimeException("Unexpected bytes or cursor after $subject.");
        }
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
