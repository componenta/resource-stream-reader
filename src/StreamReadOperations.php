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

    private function __construct() {}

    /** @phpstan-assert non-negative-int|null $value */
    public static function requireNonnegative(?int $value): void
    {
        if ($value !== null && $value < 0) {
            throw new InvalidArgumentException('Byte counts and offsets must be nonnegative.');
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
