<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Closure;
use Generator;
use Throwable;

/**
 * Shared cursor borrowing lifecycle. Composed into each transport adapter
 * to avoid allocating callbacks for individual cursor operations.
 *
 * @internal Shared implementation for the coordinated reader packages.
 * @template TStream
 */
trait StreamReadLifecycle
{
    /** @param TStream $stream */
    abstract private static function prepareRead(mixed $stream, StreamReadMode $mode, bool $absolute): bool;

    /** @param TStream $stream */
    abstract private static function saveReadPosition(mixed $stream): int;

    /** @param TStream $stream */
    abstract private static function rewindForRead(mixed $stream): void;

    /** @param TStream $stream */
    abstract private static function restoreReadPosition(mixed $stream, int $position): void;

    abstract private static function notSeekable(): Throwable;

    abstract private static function restorationFailure(Throwable $error, ?Throwable $failure): Throwable;

    /**
     * All adapter operations are lazy. Cleanup preserves the primary
     * failure, including when restoring the original cursor also fails.
     *
     * @param TStream $stream
     * @param Closure(TStream): Generator<int, string, mixed, void> $consume
     * @return Generator<int, string, mixed, void>
     */
    private static function withStream(mixed $stream, StreamReadMode $mode, bool $absolute, Closure $consume): Generator
    {
        $position = null;
        $failure = null;
        try {
            $canSeek = self::prepareRead($stream, $mode, $absolute);
            if ($absolute || $mode !== StreamReadMode::Consume) {
                if (!$canSeek && ($absolute || $mode === StreamReadMode::PreservePosition)) {
                    throw self::notSeekable();
                }
                if ($canSeek && $mode !== StreamReadMode::Consume) {
                    $position = self::saveReadPosition($stream);
                    if (!$absolute) {
                        self::rewindForRead($stream);
                    }
                }
            }
            yield from $consume($stream);
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            if ($position !== null) {
                try {
                    self::restoreReadPosition($stream, $position);
                } catch (Throwable $error) {
                    throw self::restorationFailure($error, $failure);
                }
            }
        }
    }
}
