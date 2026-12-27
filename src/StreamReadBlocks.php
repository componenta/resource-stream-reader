<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Generator;
use Throwable;

use function max;
use function min;
use function substr;

/**
 * Shared bounded block iterator, composed into transport adapters.
 *
 * @internal Shared implementation for the coordinated reader packages.
 * @template TStream
 */
trait StreamReadBlocks
{
    private const int READ_AHEAD_THRESHOLD = 8192;

    /**
     * Return at most the requested number of bytes, or null at verified EOF.
     *
     * @param TStream $stream
     * @param positive-int $length
     * @return non-empty-string|null
     */
    abstract private static function readBlock(mixed $stream, int $length): ?string;

    abstract private static function blockSizeLimitFailure(int $limit): Throwable;

    /**
     * @param TStream $stream
     * @param non-negative-int|null $maxBytes
     * @param positive-int $chunkSize
     * @return Generator<int, string, mixed, void>
     */
    private static function blocks(
        mixed $stream,
        ?int $maxBytes,
        int $chunkSize,
        bool $complete,
        bool $readAhead = false,
        bool $coalesce = true,
    ): Generator {
        $remaining = $maxBytes;
        $chunk = '';
        $readAhead = $readAhead && $chunkSize <= self::READ_AHEAD_THRESHOLD;

        while ($complete || $remaining === null || $remaining > 0) {
            $needed = $chunkSize - strlen($chunk);
            $wanted = $readAhead
                ? StreamReadOperations::CHUNK_BYTES
                : min(StreamReadOperations::CHUNK_BYTES, $needed);
            // Probe only one byte at a complete-read limit, without integer overflow.
            $length = $remaining === null ? $wanted : ($remaining <= 0 ? 1 : min($wanted, $remaining));
            $bytes = self::readBlock($stream, max(1, $length));
            if ($bytes === null) {
                break;
            }
            $count = strlen($bytes);
            if ($maxBytes !== null) {
                if ($count > $remaining) {
                    throw self::blockSizeLimitFailure($maxBytes);
                }
                $remaining -= $count;
            }

            if (!$coalesce) {
                yield $bytes;
                continue;
            }

            // The ordinary large-chunk path does not copy or split native blocks.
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

}
