<?php

declare(strict_types=1);

use Componenta\Stdlib\ResourceStreamReader as Reader;
use Componenta\Stdlib\StreamReadMode as Mode;
use Componenta\Stdlib\Exception\ResourceStreamReadException;
use Componenta\Stdlib\Exception\ResourceStreamReadSizeLimitException;
use Componenta\Stdlib\Exception\ResourceStreamReadLineSizeLimitException;
use Componenta\Stdlib\Exception\ResourceStreamSeekException;

function resourceReaderFixture(string $bytes): mixed
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);
    return $stream;
}

it('reads binary data from the beginning and restores a seekable cursor', function (): void {
    $bytes = str_repeat("a\0\xff\r\n", 20000) . 'end';
    $stream = resourceReaderFixture($bytes);
    try {
        fseek($stream, 19);
        expect(Reader::read($stream, strlen($bytes)))->toBe($bytes)
            ->and(ftell($stream))->toBe(19);
        expect(Reader::readPrefix($stream, 17))->toBe(substr($bytes, 0, 17));
        expect(Reader::readRange($stream, 2, 15))->toBe(substr($bytes, 2, 15));
        expect(Reader::readRange($stream, strlen($bytes) + 10, 2))->toBe('');
        expect(Reader::readTail($stream, 13))->toBe(substr($bytes, -13));
        expect(ftell($stream))->toBe(19)->and(is_resource($stream))->toBeTrue();
    } finally {
        fclose($stream);
    }
});

it('handles exact and exceeded limits without trusting metadata', function (): void {
    $stream = resourceReaderFixture('abcd');
    try {
        fseek($stream, 2);
        expect(fn () => Reader::read($stream, 3))->toThrow(ResourceStreamReadSizeLimitException::class);
        expect(ftell($stream))->toBe(2);
        expect(Reader::read($stream, 4))->toBe('abcd');
        expect(Reader::readPrefix($stream, 0))->toBe('');
        expect(fn () => Reader::read($stream, 0))->toThrow(ResourceStreamReadSizeLimitException::class);
        expect(fn () => Reader::readChunks($stream, 0))->toThrow(InvalidArgumentException::class);
        expect(fn () => Reader::readLines($stream, -1))->toThrow(InvalidArgumentException::class);
    } finally {
        fclose($stream);
    }
});

it('preserves binary chunk boundaries in both read ahead policies', function (int $size, bool $ahead): void {
    $bytes = str_repeat("a\0\xff\n", 20001) . 'end';
    $stream = resourceReaderFixture($bytes);
    try {
        expect(iterator_to_array(Reader::readChunks($stream, $size, strlen($bytes), readAhead: $ahead)))
            ->toBe(str_split($bytes, $size));
        expect(ftell($stream))->toBe(0);
    } finally {
        fclose($stream);
    }
})->with([1, 3, 8191, 8192, 8193, 65536, 65537])->with([false, true]);

it('does not read ahead of a yielded chunk by default in consume mode', function (): void {
    $stream = resourceReaderFixture('abcdef');
    try {
        fseek($stream, 1);
        $iterator = Reader::readChunks($stream, 2, mode: Mode::Consume);
        expect(ftell($stream))->toBe(1);
        expect($iterator->current())->toBe('bc')->and(ftell($stream))->toBe(3);
        unset($iterator);
        expect(ftell($stream))->toBe(3);
        expect(Reader::read($stream, mode: Mode::Consume))->toBe('def');
    } finally {
        fclose($stream);
    }
});

it('restores the cursor on lazy exhaustion, destruction and cancellation', function (): void {
    $stream = resourceReaderFixture("aa\nbb\n");
    try {
        fseek($stream, 2);
        $iterator = Reader::readLines($stream);
        expect($iterator->current())->toBe("aa\n");
        unset($iterator);
        expect(ftell($stream))->toBe(2);
        $iterator = Reader::readChunks($stream, 2);
        expect($iterator->current())->toBe('aa');
        $error = new LogicException('cancelled');
        try {
            $iterator->throw($error);
            throw new LogicException('Expected cancellation.');
        } catch (LogicException $caught) {
            expect($caught)->toBe($error);
        }
        expect(ftell($stream))->toBe(2);
        expect(iterator_to_array(Reader::readLines($stream)))->toBe(["aa\n", "bb\n"]);
        expect(ftell($stream))->toBe(2);
    } finally {
        fclose($stream);
    }
});

it('does not access a closed resource until a lazy reader is started', function (): void {
    $stream = resourceReaderFixture("aa\nbb\n");
    fclose($stream);

    // Construction and abandonment of an unstarted iterator are harmless.
    $chunks = Reader::readChunks($stream, 2);
    $lines = Reader::readLines($stream);
    unset($chunks, $lines);

    expect(fn () => Reader::readChunks($stream, 2)->current())->toThrow(ResourceStreamReadException::class);
    expect(fn () => Reader::readLines($stream)->current())->toThrow(ResourceStreamReadException::class);
});

it('retains line terminators and enforces line limits including LF', function (): void {
    $stream = resourceReaderFixture("\r\n\nabc\0\nlast");
    try {
        expect(iterator_to_array(Reader::readLines($stream, maxLineBytes: 5)))->toBe(["\r\n", "\n", "abc\0\n", 'last']);
        expect(fn () => iterator_to_array(Reader::readLines($stream, maxLineBytes: 4)))->toThrow(ResourceStreamReadLineSizeLimitException::class);
        expect(ftell($stream))->toBe(0);
    } finally {
        fclose($stream);
    }
});

it('rejects invalid resources and unreadable modes even for zero length', function (): void {
    $stream = fopen('php://memory', 'wb');
    try {
        // php://memory may be readable regardless of mode, so use a regular write-only file.
        $path = tempnam(sys_get_temp_dir(), 'resource-reader-');
        $file = fopen($path, 'wb');
        try {
            expect(fn () => Reader::readPrefix($file, 0))->toThrow(ResourceStreamReadException::class);
        } finally {
            fclose($file);
            unlink($path);
        }
    } finally {
        fclose($stream);
    }
    expect(fn () => Reader::read($stream))->toThrow(ResourceStreamReadException::class);
    expect(fn () => Reader::read(null))->toThrow(ResourceStreamReadException::class);
});

it('consumes nonseekable streams and rejects stalled nonblocking reads', function (): void {
    if (!function_exists('stream_socket_pair') || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Unix socket pairs required.');
    }
    [$source, $sink] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    try {
        stream_set_blocking($source, false);
        expect(fn () => Reader::read($source, mode: Mode::PreservePosition))->toThrow(ResourceStreamSeekException::class);
        expect(fn () => Reader::read($source))->toThrow(ResourceStreamReadException::class);
        fwrite($sink, 'abc');
        stream_socket_shutdown($sink, STREAM_SHUT_WR);
        expect(Reader::read($source, 3))->toBe('abc');
        expect(is_resource($source))->toBeTrue();
    } finally {
        fclose($source);
        fclose($sink);
    }
});

it('does not leave an error handler installed while a generator is suspended', function (): void {
    $stream = resourceReaderFixture('abc');
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        $iterator = Reader::readChunks($stream, 1);
        expect($iterator->current())->toBe('a');
        $previous = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        expect($previous)->toBe($handler);
        unset($iterator);
    } finally {
        restore_error_handler();
        fclose($stream);
    }
});

it('restores each current application handler across repeated reads and failures', function (): void {
    $stream = resourceReaderFixture('abcdef');
    $probe = static fn (): bool => true;
    try {
        $handlers = [static fn (): bool => true, static fn (): bool => false];
        foreach ($handlers as $handler) {
            set_error_handler($handler);
            try {
                fseek($stream, 3);
                $operations = [
                    [static fn () => Reader::readPrefix($stream, 2), 'ab'],
                    [static fn () => Reader::readRange($stream, 1, 2), 'bc'],
                    [static fn () => Reader::readTail($stream, 2), 'ef'],
                ];
                foreach ($operations as [$read, $expected]) {
                    expect($read())->toBe($expected)
                        ->and(ftell($stream))->toBe(3);
                    $previous = set_error_handler($probe);
                    restore_error_handler();
                    expect($previous)->toBe($handler);
                }
                expect(fn () => Reader::read($stream, 2))->toThrow(ResourceStreamReadSizeLimitException::class);
                expect(ftell($stream))->toBe(3);
                $previous = set_error_handler($probe);
                restore_error_handler();
                expect($previous)->toBe($handler);

                $iterator = Reader::readChunks($stream, 2);
                expect($iterator->current())->toBe('ab');
                $previous = set_error_handler($probe);
                restore_error_handler();
                expect($previous)->toBe($handler);
                unset($iterator);
                expect(ftell($stream))->toBe(3);
                $previous = set_error_handler($probe);
                restore_error_handler();
                expect($previous)->toBe($handler);
            } finally {
                restore_error_handler();
            }
        }
        expect(is_resource($stream))->toBeTrue();
    } finally {
        fclose($stream);
    }
});

it('restores the application handler between chunk yields in independent fibers', function (): void {
    $left = resourceReaderFixture('abcd');
    $right = resourceReaderFixture('wxyz');
    fseek($left, 1);
    fseek($right, 2);
    $read = static function (mixed $stream): void {
        foreach (Reader::readChunks($stream, 2) as $chunk) {
            Fiber::suspend($chunk);
        }
    };
    $first = new Fiber($read);
    $second = new Fiber($read);
    $notices = [];
    set_error_handler(static function (int $severity) use (&$notices): bool {
        $notices[] = $severity;
        return true;
    }, E_USER_NOTICE);
    try {
        expect($first->start($left))->toBe('ab');
        expect($second->start($right))->toBe('wx');
        trigger_error('Test notice between reader yields.', E_USER_NOTICE);
        expect($notices)->toBe([E_USER_NOTICE]);
        expect($second->resume())->toBe('yz')->and($first->resume())->toBe('cd');
        $first->resume();
        $second->resume();
        expect($first->isTerminated())->toBeTrue()->and($second->isTerminated())->toBeTrue();
        expect(ftell($left))->toBe(1)->and(ftell($right))->toBe(2);
    } finally {
        unset($first, $second);
        restore_error_handler();
        fclose($left);
        fclose($right);
    }
});

it('consumes at most one extra byte when checking a complete-read limit', function (): void {
    $stream = resourceReaderFixture('abcde');
    try {
        expect(fn () => Reader::read($stream, 2, Mode::Consume))->toThrow(ResourceStreamReadSizeLimitException::class);
        expect(ftell($stream))->toBe(3);
        expect(Reader::readPrefix($stream, 1, Mode::Consume))->toBe('d');
        expect(ftell($stream))->toBe(4);
        expect(Reader::read($stream, 1, Mode::Consume))->toBe('e');
    } finally {
        fclose($stream);
    }
});

it('reads transformed bytes from a native read filter in consume mode', function (): void {
    $stream = resourceReaderFixture('abc');
    $filter = stream_filter_append($stream, 'string.rot13', STREAM_FILTER_READ);
    try {
        expect(is_resource($filter))->toBeTrue();
        expect(Reader::read($stream, 3, Mode::Consume))->toBe('nop');
    } finally {
        fclose($stream);
    }
});

it('does not consume nonseekable input when rejecting absolute operations and probes exactly one extra byte at a limit', function (): void {
    if (!function_exists('stream_socket_pair') || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Unix socket pairs required.');
    }
    [$source, $sink] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    try {
        fwrite($sink, 'abcde');
        stream_socket_shutdown($sink, STREAM_SHUT_WR);
        expect(fn () => Reader::readRange($source, 1, 2, Mode::Consume))->toThrow(ResourceStreamSeekException::class);
        expect(fn () => Reader::readTail($source, 2, Mode::Consume))->toThrow(ResourceStreamSeekException::class);
        expect(Reader::readPrefix($source, 0))->toBe('');
        expect(Reader::readPrefix($source, 1))->toBe('a');
        expect(fn () => Reader::read($source, 2))->toThrow(ResourceStreamReadSizeLimitException::class);
        expect(Reader::read($source, 1))->toBe('e');
        expect(is_resource($source))->toBeTrue();
    } finally {
        fclose($source);
        fclose($sink);
    }
});

it('reports an actual socket read timeout instead of returning truncated complete content', function (): void {
    if (!function_exists('stream_socket_pair') || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Unix socket pairs required.');
    }
    [$source, $sink] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    try {
        expect(stream_set_timeout($source, 0, 20000))->toBeTrue();
        fwrite($sink, 'abc');
        expect(fn () => Reader::read($source))->toThrow(ResourceStreamReadException::class);
        expect(stream_get_meta_data($source)['timed_out'])->toBeTrue();
        expect(is_resource($source))->toBeTrue();
        fwrite($sink, 'def');
        stream_socket_shutdown($sink, STREAM_SHUT_WR);
        expect(Reader::read($source))->toBe('def');
    } finally {
        fclose($source);
        fclose($sink);
    }
});
