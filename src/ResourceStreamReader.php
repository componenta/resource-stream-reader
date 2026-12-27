<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Exception\ResourceStreamReadExceptionInterface;
use Componenta\Stdlib\Exception\ResourceStreamReadException;
use Componenta\Stdlib\Exception\ResourceStreamReadLineSizeLimitException;
use Componenta\Stdlib\Exception\ResourceStreamReadSizeLimitException;
use Componenta\Stdlib\Exception\ResourceStreamSeekException;
use Componenta\Stdlib\Exception\ResourceStreamPositionRestoreException;
use Componenta\Stdlib\Internal\ResourceStreamReadExtent;

use function in_array;

/** Bounded binary reads from caller-owned native PHP streams. */
final class ResourceStreamReader
{
    /** @use StreamReadLifecycle<resource> */
    use StreamReadLifecycle;

    /** @use StreamReadBlocks<resource> */
    use StreamReadBlocks;

    /** @var (\Closure(int, string, string, int): never)|null */
    private static ?\Closure $warningHandler = null;

    private function __construct() {}

    /** @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function read(mixed $stream, ?int $maxBytes = null, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        return StreamReadOperations::collect(self::readChunks($stream, maxBytes: $maxBytes, mode: $mode));
    }

    /** Read up to maxBytes from the position selected by the mode.
     * @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readPrefix(mixed $stream, int $maxBytes, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        StreamReadOperations::requireNonnegative($maxBytes);
        return StreamReadOperations::collect(self::withStream(
            $stream, $mode, false,
            self::blocks($stream, $maxBytes, StreamReadOperations::CHUNK_BYTES, false),
        ));
    }

    /** Absolute offset; requires a seekable stream.
     *  @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readRange(mixed $stream, int $offset, int $length, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        StreamReadOperations::requireNonnegative($offset);
        StreamReadOperations::requireNonnegative($length);
        return StreamReadOperations::collect(self::withStream(
            $stream, $mode, true, self::rangeBlocks($stream, $offset, $length),
        ));
    }

    /** Seek to the native end; requires a stream supporting SEEK_END.
     *  @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readTail(mixed $stream, int $length, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        StreamReadOperations::requireNonnegative($length);
        return StreamReadOperations::collect(self::withStream(
            $stream, $mode, true, self::tailBlocks($stream, $length),
        ));
    }

    /** Exact logical chunks except the last. Opt-in read-ahead may advance the
     *  native cursor beyond the yielded chunk in Consume mode.
     *  @param resource $stream
     *  @return \Generator<int, string, mixed, void>
     *  @throws \InvalidArgumentException At call time.
     *  @throws ResourceStreamReadExceptionInterface During iteration.
     */
    public static function readChunks(
        mixed $stream,
        int $chunkSize = StreamReadOperations::CHUNK_BYTES,
        ?int $maxBytes = null,
        StreamReadMode $mode = StreamReadMode::Auto,
        bool $readAhead = false,
    ): \Generator {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be positive.');
        }
        StreamReadOperations::requireNonnegative($maxBytes);
        return self::withStream(
            $stream, $mode, false, self::blocks($stream, $maxBytes, $chunkSize, true, $readAhead),
        );
    }

    /** LF-delimited binary lines retaining terminators. May read ahead within a native request.
     *  @param resource $stream
     *  @return \Generator<int, string, mixed, void>
     *  @throws \InvalidArgumentException At call time.
     *  @throws ResourceStreamReadExceptionInterface During iteration.
     */
    public static function readLines(mixed $stream, ?int $maxBytes = null, ?int $maxLineBytes = null, StreamReadMode $mode = StreamReadMode::Auto): \Generator
    {
        StreamReadOperations::requireNonnegative($maxBytes);
        StreamReadOperations::requireNonnegative($maxLineBytes);
        return self::withStream(
            $stream, $mode, false, self::lines($stream, $maxBytes, $maxLineBytes),
        );
    }

    /**
     * @param resource $stream
     * @param non-negative-int $offset
     * @param non-negative-int $length
     * @return \Generator<int, string, mixed, void>
     */
    private static function rangeBlocks(mixed $stream, int $offset, int $length): \Generator
    {
        self::seek($stream, $offset);
        yield from self::blocks($stream, $length, StreamReadOperations::CHUNK_BYTES, false);
    }

    /**
     * @param resource $stream
     * @param non-negative-int $length
     * @return \Generator<int, string, mixed, void>
     */
    private static function tailBlocks(mixed $stream, int $length): \Generator
    {
        // Validate both capabilities before moving a caller-owned cursor.
        self::requirePositioning();
        self::seek($stream, 0, SEEK_END);
        $size = self::tell($stream);
        $length = ResourceStreamReadExtent::tailLength($stream, $size, $length, PHP_INT_SIZE);
        self::seek($stream, $size - $length);
        yield from self::blocks($stream, $length, StreamReadOperations::CHUNK_BYTES, false);
    }

    /** @param resource $stream */
    private static function prepareRead(mixed $stream, StreamReadMode $mode, bool $absolute): bool
    {
        // Native PHP function availability is fixed for the process.
        static $capabilitiesChecked = false;
        if (!$capabilitiesChecked) {
            foreach (['stream_get_meta_data', 'fread', 'feof', 'set_error_handler', 'restore_error_handler'] as $function) {
                if (!function_exists($function)) {
                    throw new ResourceStreamReadException('Required native read function is unavailable: ' . $function);
                }
            }
            $capabilitiesChecked = true;
        }
        $handle = self::requireOpen($stream);
        set_error_handler(self::$warningHandler ??= self::nativeWarning(...), E_WARNING | E_NOTICE);
        try {
            $metadata = stream_get_meta_data($handle);
            self::requireOpen($handle);
        } catch (\ErrorException|\ValueError $error) {
            throw new ResourceStreamReadException('Unable to inspect stream metadata.', previous: $error);
        } finally {
            restore_error_handler();
        }
        if (strpbrk($metadata['mode'], 'r+') === false) {
            throw new ResourceStreamReadException('Stream is not readable.');
        }

        $seekable = $metadata['seekable'];
        // An absolute consuming read requires fseek but not a saved cursor.
        // Preserve the nonseekable rejection before testing that capability.
        if ($seekable && $absolute && $mode === StreamReadMode::Consume && !function_exists('fseek')) {
            throw new ResourceStreamSeekException('Native stream seeking is unavailable.');
        }
        return $seekable;
    }

    /** @param resource $stream */
    private static function saveReadPosition(mixed $stream): int
    {
        self::requirePositioning();
        return self::tell($stream);
    }

    /** @param resource $stream */
    private static function rewindForRead(mixed $stream): void
    {
        self::seek($stream, 0);
    }

    /** @param resource $stream */
    private static function restoreReadPosition(mixed $stream, int $position): void
    {
        self::seek($stream, $position);
    }

    private static function notSeekable(): ResourceStreamSeekException
    {
        return new ResourceStreamSeekException('Stream is not seekable.');
    }

    private static function restorationFailure(\Throwable $error, ?\Throwable $failure): ResourceStreamPositionRestoreException
    {
        return new ResourceStreamPositionRestoreException($error, $failure);
    }

    /** @return resource */
    private static function requireOpen(mixed $stream): mixed
    {
        if (!is_resource($stream) || !in_array(get_resource_type($stream), ['stream', 'persistent stream'], true)) {
            throw new ResourceStreamReadException('Expected an open PHP stream resource.');
        }
        return $stream;
    }

    /** A previously verified resource cannot change type, but may be closed. */
    private static function assertStillOpen(mixed $stream): void
    {
        if (!is_resource($stream)) {
            throw new ResourceStreamReadException('Stream is no longer open.');
        }
    }

    private static function requirePositioning(): void
    {
        if (!function_exists('fseek') || !function_exists('ftell')) {
            throw new ResourceStreamSeekException('Native stream positioning is unavailable.');
        }
    }

    /** @param resource $handle */
    private static function seek($handle, int $offset, int $whence = SEEK_SET): void
    {
        if (!function_exists('fseek')) {
            throw new ResourceStreamSeekException('Native stream seeking is unavailable.');
        }
        set_error_handler(self::$warningHandler ??= self::nativeWarning(...), E_WARNING | E_NOTICE);
        try {
            if (fseek(self::requireOpen($handle), $offset, $whence) !== 0) {
                throw new ResourceStreamSeekException('Unable to seek stream.');
            }
        } catch (\ErrorException|\ValueError $error) {
            throw new ResourceStreamSeekException('Unable to seek stream.', previous: $error);
        } finally {
            restore_error_handler();
        }
    }

    /** @param resource $handle
     *  @return non-negative-int
     */
    private static function tell($handle): int
    {
        if (!function_exists('ftell')) {
            throw new ResourceStreamSeekException('Native stream positioning is unavailable.');
        }
        set_error_handler(self::$warningHandler ??= self::nativeWarning(...), E_WARNING | E_NOTICE);
        try {
            $position = ftell(self::requireOpen($handle));
            if ($position === false || $position < 0) {
                throw new ResourceStreamSeekException('Unable to determine stream position.');
            }
            return $position;
        } catch (\ErrorException|\ValueError $error) {
            throw new ResourceStreamSeekException('Unable to determine stream position.', previous: $error);
        } finally {
            restore_error_handler();
        }
    }

    private static function nativeWarning(int $severity, string $message, string $file, int $line): never
    {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    }

    private static function blockSizeLimitFailure(int $limit): ResourceStreamReadSizeLimitException
    {
        return new ResourceStreamReadSizeLimitException($limit);
    }

    /**
     * @param resource $handle
     * @param positive-int $length
     * @return non-empty-string|null
     * @throws ResourceStreamReadException
     */
    private static function readBlock(mixed $handle, int $length): ?string
    {
        set_error_handler(self::$warningHandler ??= self::nativeWarning(...), E_WARNING | E_NOTICE);
        try {
            self::assertStillOpen($handle);
            if (feof($handle)) {
                return null;
            }
            self::assertStillOpen($handle);
            $chunk = fread($handle, $length);
            if ($chunk === false || strlen($chunk) > $length) {
                throw new ResourceStreamReadException('Unable to read stream content.');
            }
            if ($chunk === '') {
                self::assertStillOpen($handle);
                if (!feof($handle)) {
                    throw new ResourceStreamReadException('Stream made no progress before EOF.');
                }
                return null;
            }
            return $chunk;
        } catch (\ErrorException|\ValueError $error) {
            throw new ResourceStreamReadException('Unable to read stream content.', previous: $error);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param resource $handle
     * @param non-negative-int|null $maxBytes
     * @param non-negative-int|null $maxLineBytes
     * @return \Generator<int, string, mixed, void>
     * @throws ResourceStreamReadExceptionInterface
     */
    private static function lines($handle, ?int $maxBytes, ?int $maxLineBytes): \Generator
    {
        return StreamReadOperations::lines(
            self::blocks($handle, $maxBytes, StreamReadOperations::CHUNK_BYTES, complete: true, coalesce: false),
            $maxLineBytes,
            static fn (int $limit): ResourceStreamReadLineSizeLimitException => new ResourceStreamReadLineSizeLimitException($limit),
        );
    }
}
