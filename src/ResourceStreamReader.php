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

/** Bounded binary reads from caller-owned native PHP streams. */
final class ResourceStreamReader
{
    private function __construct() {}

    /** @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function read(mixed $stream, ?int $maxBytes = null, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        return StreamReadOperations::collect(self::readChunks($stream, maxBytes: $maxBytes, mode: $mode));
    }

    /** @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readPrefix(mixed $stream, int $maxBytes, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        StreamReadOperations::requireNonnegative($maxBytes);
        return StreamReadOperations::collect(self::withStream($stream, $mode, false,
            static function ($handle) use ($maxBytes): \Generator {
                return self::blocks($handle, $maxBytes, StreamReadOperations::CHUNK_BYTES, false);
            }));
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
        return StreamReadOperations::collect(self::withStream($stream, $mode, true,
            static function ($handle) use ($offset, $length): \Generator {
                self::seek($handle, $offset);
                yield from self::blocks($handle, $length, StreamReadOperations::CHUNK_BYTES, false);
            }));
    }

    /** Seek to the native end; requires a stream supporting SEEK_END.
     *  @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readTail(mixed $stream, int $length, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        StreamReadOperations::requireNonnegative($length);
        return StreamReadOperations::collect(self::withStream($stream, $mode, true,
            static function ($handle) use ($length): \Generator {
                // Validate both capabilities before moving a caller-owned cursor.
                self::requirePositioning();
                self::seek($handle, 0, SEEK_END);
                $size = self::tell($handle);
                $length = ResourceStreamReadExtent::tailLength($handle, $size, $length, PHP_INT_SIZE);
                self::seek($handle, $size - $length);
                yield from self::blocks($handle, $length, StreamReadOperations::CHUNK_BYTES, false);
            }));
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
        return self::withStream($stream, $mode, false,
            static function ($handle) use ($maxBytes, $chunkSize, $readAhead): \Generator {
                return self::blocks($handle, $maxBytes, $chunkSize, true, $readAhead);
            });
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
        return self::withStream($stream, $mode, false,
            static function ($handle) use ($maxBytes, $maxLineBytes): \Generator {
                return self::lines($handle, $maxBytes, $maxLineBytes);
            });
    }

    /**
     * @param \Closure(resource): \Generator<int, string, mixed, void> $consume
     * @return \Generator<int, string, mixed, void>
     */
    private static function withStream(mixed $stream, StreamReadMode $mode, bool $absolute, \Closure $consume): \Generator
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
        set_error_handler(self::nativeWarning(...), E_WARNING | E_NOTICE);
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

        $operation = static function () use ($consume, $handle): \Generator {
            return $consume($handle);
        };
        yield from StreamReadOperations::positioned(
            $mode,
            $absolute,
            static function () use ($metadata, $absolute, $mode): bool {
                // In absolute Consume mode no saved cursor is needed,
                // but the native seek capability must still be available.
                if ($metadata['seekable'] && $absolute && $mode === StreamReadMode::Consume && !function_exists('fseek')) {
                    throw new ResourceStreamSeekException('Native stream seeking is unavailable.');
                }
                return $metadata['seekable'];
            },
            static function () use ($handle): int {
                self::requirePositioning();
                return self::tell($handle);
            },
            static function () use ($handle): void {
                self::seek($handle, 0);
            },
            static function (int $position) use ($handle): void {
                self::seek($handle, $position);
            },
            static fn (): ResourceStreamSeekException => new ResourceStreamSeekException('Stream is not seekable.'),
            static fn (\Throwable $error, ?\Throwable $failure): ResourceStreamPositionRestoreException =>
                new ResourceStreamPositionRestoreException($error, $failure),
            $operation,
        );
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
        set_error_handler(self::nativeWarning(...), E_WARNING | E_NOTICE);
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
        set_error_handler(self::nativeWarning(...), E_WARNING | E_NOTICE);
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

    /**
     * @param resource $handle
     * @param non-negative-int|null $maxBytes
     * @param positive-int $chunkSize
     * @return \Generator<int, string, mixed, void>
     * @throws ResourceStreamReadException
     * @throws ResourceStreamReadSizeLimitException
     */
    private static function blocks($handle, ?int $maxBytes, int $chunkSize, bool $complete, bool $readAhead = false, bool $coalesce = true): \Generator
    {
        return StreamReadOperations::blocks(
            static fn (int $length): ?string => self::readNative($handle, $length),
            $maxBytes,
            $chunkSize,
            $complete,
            static fn (int $limit): ResourceStreamReadSizeLimitException => new ResourceStreamReadSizeLimitException($limit),
            $readAhead,
            $coalesce,
        );
    }

    /**
     * @param resource $handle
     * @param positive-int $length
     * @return non-empty-string|null
     * @throws ResourceStreamReadException
     */
    private static function readNative($handle, int $length): ?string
    {
        set_error_handler(self::nativeWarning(...), E_WARNING | E_NOTICE);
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
