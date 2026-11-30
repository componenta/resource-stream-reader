<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\ResourceStreamPositionRestoreException;
use Componenta\Stdlib\Exception\ResourceStreamReadException;
use Componenta\Stdlib\Exception\ResourceStreamSeekException;
use Componenta\Stdlib\ResourceStreamReader;
use PHPUnit\Framework\Assert;

/** A readable seekable source whose underlying I/O can fail independently of the reader. */
final class RestoreFaultStream
{
    public mixed $context;
    public static bool $failRead = false;
    public static bool $failRestore = false;
    public static int $restoreAttempts = 0;
    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        if ($whence !== SEEK_SET) {
            return false;
        }
        if ($offset === 65536 && self::$failRestore) {
            ++self::$restoreAttempts;
            return false;
        }
        $this->position = $offset;
        return true;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_read(int $count): string
    {
        if (self::$failRead) {
            throw new \ErrorException('Underlying source read failed.');
        }
        $bytes = str_repeat('x', min($count, max(0, 131072 - $this->position)));
        $this->position += strlen($bytes);
        return $bytes;
    }

    public function stream_eof(): bool
    {
        return $this->position >= 131072;
    }
}

it('reports restoration failure distinctly and retains an earlier read failure when present', function (bool $readFails): void {
    $scheme = 'componentarestorefault';
    Assert::assertTrue(stream_wrapper_register($scheme, RestoreFaultStream::class));
    $stream = null;
    RestoreFaultStream::$failRestore = false;
    RestoreFaultStream::$failRead = false;
    RestoreFaultStream::$restoreAttempts = 0;
    $caller = static function (): never { throw new LogicException('Native diagnostic escaped the reader.'); };
    set_error_handler($caller);

    try {
        $stream = fopen($scheme . '://fixture', 'rb');
        Assert::assertIsResource($stream);
        Assert::assertSame(0, fseek($stream, 65536));
        Assert::assertSame(65536, ftell($stream));
        RestoreFaultStream::$failRestore = true;
        RestoreFaultStream::$failRead = $readFails;

        try {
            ResourceStreamReader::readPrefix($stream, 2);
            Assert::fail('Expected failure to restore the original stream position.');
        } catch (ResourceStreamPositionRestoreException $failure) {
            Assert::assertInstanceOf(ResourceStreamSeekException::class, $failure->getPrevious());
            if ($readFails) {
                Assert::assertInstanceOf(ResourceStreamReadException::class, $failure->readFailure);
                Assert::assertInstanceOf(ErrorException::class, $failure->readFailure->getPrevious());
                Assert::assertSame('Underlying source read failed.', $failure->readFailure->getPrevious()->getMessage());
            } else {
                Assert::assertNull($failure->readFailure);
            }
        }
        Assert::assertSame(1, RestoreFaultStream::$restoreAttempts);
        Assert::assertTrue(is_resource($stream));
        $installed = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        Assert::assertSame($caller, $installed);

        // A failed operation does not take ownership or prevent a later read.
        RestoreFaultStream::$failRestore = false;
        RestoreFaultStream::$failRead = false;
        Assert::assertSame('xx', ResourceStreamReader::readPrefix($stream, 2));
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        restore_error_handler();
        stream_wrapper_unregister($scheme);
    }
})->with([false, true]);
