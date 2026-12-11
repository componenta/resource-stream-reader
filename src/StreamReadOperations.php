<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Closure;
use Generator;
use InvalidArgumentException;
use Throwable;

/**
 * Shared transport-independent bounded byte and line processing.
 *
 * The adapter validates individual reads and reports EOF as null. It
 * owns positioning, diagnostics, failure translation and stream lifetime.
 */
final class StreamReadOperations
{
    public const int CHUNK_BYTES = 65536;
    private const int READ_AHEAD_THRESHOLD = 8192;

    private function __construct() {}

    /** @phpstan-assert non-negative-int|null $value */
    public static function requireNonnegative(?int $value): void
    {
        if ($value !== null && $value < 0) {
            throw new InvalidArgumentException('Byte counts and offsets must be nonnegative.');
        }
    }

    /**
     * @param Closure(positive-int): (non-empty-string|null) $read
     *     Return at most the requested bytes, or null only for verified EOF.
     * @param Closure(int): Throwable $limitFailure
     * @param non-negative-int|null $maxBytes
     * @param positive-int $chunkSize
     * @return Generator<int, string, mixed, void>
     */
    public static function blocks(
        Closure $read,
        ?int $maxBytes,
        int $chunkSize,
        bool $complete,
        Closure $limitFailure,
        bool $readAhead = false,
        bool $coalesce = true,
    ): Generator {
        $remaining = $maxBytes;
        $chunk = '';
        $readAhead = $readAhead && $chunkSize <= self::READ_AHEAD_THRESHOLD;

        while ($complete || $remaining === null || $remaining > 0) {
            $wanted = $readAhead
                ? self::CHUNK_BYTES
                : min(self::CHUNK_BYTES, $chunkSize - strlen($chunk));
            // Probe only one byte at a complete-read limit, without integer overflow.
            $length = $remaining === null ? $wanted : ($remaining <= 0 ? 1 : min($wanted, $remaining));
            $bytes = $read(max(1, $length));
            if ($bytes === null) {
                break;
            }
            $count = strlen($bytes);
            if ($maxBytes !== null) {
                if ($count > $remaining) {
                    throw $limitFailure($maxBytes);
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
     * @param iterable<int, string> $blocks
     * @param non-negative-int|null $maxLineBytes
     * @param Closure(int): Throwable $limitFailure
     * @return Generator<int, string, mixed, void>
     */
    public static function lines(iterable $blocks, ?int $maxLineBytes, Closure $limitFailure): Generator
    {
        $line = '';
        foreach ($blocks as $block) {
            $offset = 0;
            $blockLength = strlen($block);
            while ($offset < $blockLength) {
                $newline = strpos($block, "\n", $offset);
                $end = $newline === false ? $blockLength : $newline + 1;
                $length = $end - $offset;
                if ($maxLineBytes !== null && strlen($line) > $maxLineBytes - $length) {
                    throw $limitFailure($maxLineBytes);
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

    /**
     * Borrow a cursor for a read operation. Save and restore only when the
     * selected mode requires it. All adapter operations are lazy; cleanup
     * preserves the primary failure, even when restoration also fails.
     *
     * @param Closure(): bool $seekable
     * @param Closure(): int $tell Adapter validates the native position.
     * @param Closure(): void $rewind
     * @param Closure(int): void $restore
     * @param Closure(): Throwable $notSeekable
     * @param Closure(Throwable, ?Throwable): Throwable $restoreFailure
     * @param Closure(): Generator<int, string, mixed, void> $consume
     * @return Generator<int, string, mixed, void>
     */
    public static function positioned(
        StreamReadMode $mode,
        bool $absolute,
        Closure $seekable,
        Closure $tell,
        Closure $rewind,
        Closure $restore,
        Closure $notSeekable,
        Closure $restoreFailure,
        Closure $consume,
    ): Generator {
        $position = null;
        $failure = null;
        try {
            if ($absolute || $mode !== StreamReadMode::Consume) {
                $canSeek = $seekable();
                if (!$canSeek && ($absolute || $mode === StreamReadMode::PreservePosition)) {
                    throw $notSeekable();
                }
                if ($canSeek && $mode !== StreamReadMode::Consume) {
                    $position = $tell();
                    if (!$absolute) {
                        $rewind();
                    }
                }
            }
            yield from $consume();
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            if ($position !== null) {
                try {
                    $restore($position);
                } catch (Throwable $error) {
                    throw $restoreFailure($error, $failure);
                }
            }
        }
    }

    /** @param iterable<int, string> $chunks */
    public static function collect(iterable $chunks): string
    {
        $content = '';
        foreach ($chunks as $chunk) {
            $content .= $chunk;
        }
        return $content;
    }

    /**
     * Check whether a claimed nonnegative length is the actual end.
     * The positioned probe must consume up to its requested length or
     * verified EOF. At most two bytes are requested, even at PHP_INT_MAX.
     *
     * @param non-negative-int $size
     * @param Closure(non-negative-int, positive-int): string $readAt
     */
    public static function matchesEnd(int $size, Closure $readAt): bool
    {
        $boundary = $readAt(max(0, $size - 1), $size === 0 ? 1 : 2);
        return strlen($boundary) === ($size === 0 ? 0 : 1);
    }
}
