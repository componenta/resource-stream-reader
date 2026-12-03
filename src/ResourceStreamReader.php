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
    private const int READ_CHUNK_BYTES = 65536;
    private const int READ_AHEAD_THRESHOLD = 8192;

    private function __construct() {}

    /** @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function read(mixed $stream, ?int $maxBytes = null, ResourceStreamReadMode $mode = ResourceStreamReadMode::Auto): string
    {
        return self::collect(self::readChunks($stream, maxBytes: $maxBytes, mode: $mode));
    }

    /** @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readPrefix(mixed $stream, int $maxBytes, ResourceStreamReadMode $mode = ResourceStreamReadMode::Auto): string
    {
        self::requireNonnegative($maxBytes);
        return self::collect(self::withStream($stream, $mode, false,
            static function ($handle) use ($maxBytes): \Generator {
                return self::blocks($handle, $maxBytes, self::READ_CHUNK_BYTES, false);
            }));
    }

    /** Absolute offset; requires a seekable stream.
     *  @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readRange(mixed $stream, int $offset, int $length, ResourceStreamReadMode $mode = ResourceStreamReadMode::Auto): string
    {
        self::requireNonnegative($offset);
        self::requireNonnegative($length);
        return self::collect(self::withStream($stream, $mode, true,
            static function ($handle) use ($offset, $length): \Generator {
                self::seek($handle, $offset);
                yield from self::blocks($handle, $length, self::READ_CHUNK_BYTES, false);
            }));
    }

    /** Seek to the native end; requires a stream supporting SEEK_END.
     *  @param resource $stream
     *  @throws ResourceStreamReadExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readTail(mixed $stream, int $length, ResourceStreamReadMode $mode = ResourceStreamReadMode::Auto): string
    {
        self::requireNonnegative($length);
        return self::collect(self::withStream($stream, $mode, true,
            static function ($handle) use ($length): \Generator {
                // Validate both capabilities before moving a caller-owned cursor.
                self::requirePositioning();
                self::seek($handle, 0, SEEK_END);
                $size = self::tell($handle);
                $length = ResourceStreamReadExtent::tailLength($handle, $size, $length, PHP_INT_SIZE);
                self::seek($handle, $size - $length);
                yield from self::blocks($handle, $length, self::READ_CHUNK_BYTES, false);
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
        int $chunkSize = self::READ_CHUNK_BYTES,
        ?int $maxBytes = null,
        ResourceStreamReadMode $mode = ResourceStreamReadMode::Auto,
        bool $readAhead = false,
    ): \Generator {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be positive.');
        }
        self::requireNonnegative($maxBytes);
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
    public static function readLines(mixed $stream, ?int $maxBytes = null, ?int $maxLineBytes = null, ResourceStreamReadMode $mode = ResourceStreamReadMode::Auto): \Generator
    {
        self::requireNonnegative($maxBytes);
        self::requireNonnegative($maxLineBytes);
        return self::withStream($stream, $mode, false,
            static function ($handle) use ($maxBytes, $maxLineBytes): \Generator {
                return self::lines($handle, $maxBytes, $maxLineBytes);
            });
    }

    /**
     * @param \Closure(resource): \Generator<int, string, mixed, void> $consume
     * @return \Generator<int, string, mixed, void>
     */
    private static function withStream(mixed $stream, ResourceStreamReadMode $mode, bool $absolute, \Closure $consume): \Generator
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
        $position = null;
        $failure = null;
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

        try {
            if ($absolute || $mode !== ResourceStreamReadMode::Consume) {
                $seekable = $metadata['seekable'];
                if (!$seekable && ($absolute || $mode === ResourceStreamReadMode::PreservePosition)) {
                    throw new ResourceStreamSeekException('Stream is not seekable.');
                }
                if ($seekable && $mode !== ResourceStreamReadMode::Consume) {
                    self::requirePositioning();
                    $position = self::tell($handle);
                    if (!$absolute) {
                        self::seek($handle, 0);
                    }
                } elseif ($absolute && !function_exists('fseek')) {
                    throw new ResourceStreamSeekException('Native stream seeking is unavailable.');
                }
            }
            yield from $consume($handle);
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            if ($position !== null) {
                try {
                    self::seek($handle, $position);
                } catch (\Throwable $error) {
                    throw new ResourceStreamPositionRestoreException($error, $failure);
                }
            }
        }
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
     * @return \Generator<int, string, mixed, void>
     * @throws ResourceStreamReadException
     * @throws ResourceStreamReadSizeLimitException
     */
    private static function blocks($handle, ?int $maxBytes, int $chunkSize, bool $complete, bool $readAhead = false, bool $coalesce = true): \Generator
    {
        $remaining = $maxBytes;
        $chunk = '';
        $readAhead = $readAhead && $chunkSize <= self::READ_AHEAD_THRESHOLD;

        while ($complete || $remaining === null || $remaining > 0) {
            $wanted = $readAhead
                ? self::READ_CHUNK_BYTES
                : min(self::READ_CHUNK_BYTES, $chunkSize - strlen($chunk));
            // Probe only one byte at a complete-read limit, without integer overflow.
            $length = $remaining === null ? $wanted : ($remaining <= 0 ? 1 : min($wanted, $remaining));
            $bytes = self::readNative($handle, max(1, $length));
            if ($bytes === null) {
                break;
            }
            $count = strlen($bytes);
            if ($maxBytes !== null) {
                if ($count > $remaining) {
                    throw new ResourceStreamReadSizeLimitException($maxBytes);
                }
                $remaining -= $count;
            }

            if (!$coalesce) {
                yield $bytes;
                continue;
            }

            // The ordinary large-chunk path does not copy or split native blocks.
            $needed = $chunkSize - strlen($chunk);
            if ($count <= $needed) {
                $chunk .= $bytes;
                if ($count === $needed) {
                    yield $chunk;
                    $chunk = '';
                }
                continue;
            }

            // Small logical chunks share a bounded native read buffer. Carry a
            // partial chunk across short reads; never yield an empty chunk.
            $offset = 0;
            if ($chunk !== '') {
                $chunk .= substr($bytes, 0, $needed);
                $offset = $needed;
                yield $chunk;
                $chunk = '';
            }
            while ($count - $offset >= $chunkSize) {
                yield substr($bytes, $offset, $chunkSize);
                $offset += $chunkSize;
            }
            if ($offset < $count) {
                $chunk = substr($bytes, $offset);
            }
        }
        if ($chunk !== '') {
            yield $chunk;
        }
    }

    /**
     * @param resource $handle
     * @param positive-int $length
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
     * @return \Generator<int, string, mixed, void>
     * @throws ResourceStreamReadExceptionInterface
     */
    private static function lines($handle, ?int $maxBytes, ?int $maxLineBytes): \Generator
    {
        $line = '';
        foreach (self::blocks($handle, $maxBytes, self::READ_CHUNK_BYTES, complete: true, coalesce: false) as $block) {
            $offset = 0;
            $blockLength = strlen($block);
            while ($offset < $blockLength) {
                $newline = strpos($block, "\n", $offset);
                $end = $newline === false ? $blockLength : $newline + 1;
                $length = $end - $offset;
                if ($maxLineBytes !== null && strlen($line) > $maxLineBytes - $length) {
                    throw new ResourceStreamReadLineSizeLimitException($maxLineBytes);
                }
                $line .= substr($block, $offset, $length);
                $offset = $end;
                if ($newline !== false) {
                    yield $line;
                    $line = '';
                }
            }
        }
        if ($line !== '') {
            yield $line;
        }
    }

    /** @throws \InvalidArgumentException
     *  @phpstan-assert non-negative-int|null $value
     */
    private static function requireNonnegative(?int $value): void
    {
        if ($value !== null && $value < 0) {
            throw new \InvalidArgumentException('Byte counts and offsets must be nonnegative.');
        }
    }

    /** @param iterable<int, string> $chunks */
    private static function collect(iterable $chunks): string
    {
        $content = '';
        foreach ($chunks as $chunk) {
            $content .= $chunk;
        }
        return $content;
    }

}
