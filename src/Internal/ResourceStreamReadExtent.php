<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\ResourceStreamSeekException;
use Componenta\Stdlib\ResourceStreamReader;
use Componenta\Stdlib\StreamReadMode;
use Componenta\Stdlib\StreamReadOperations;

use function min;

/** @internal Verify a narrow native end before using it as an absolute offset. */
final class ResourceStreamReadExtent
{
    /** @param resource $handle
     *  @param non-negative-int $size
     *  @param non-negative-int $length
     *  @return non-negative-int
     */
    public static function tailLength(mixed $handle, int $size, int $length, int $integerBytes): int
    {
        if ($integerBytes === 4) {
            // A wrapped position can be positive. Check its last byte and EOF.
            // Absolute range reads do not depend on potentially wrapped size.
            if (!StreamReadOperations::matchesEnd(
                $size,
                static fn (int $offset, int $count): string => ResourceStreamReader::readRange(
                    $handle, $offset, $count, StreamReadMode::Consume,
                ),
            )) {
                throw new ResourceStreamSeekException('Unable to verify reported stream length.');
            }
        }
        return min($size, $length);
    }
}
