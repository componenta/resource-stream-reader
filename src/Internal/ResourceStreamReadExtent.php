<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\ResourceStreamSeekException;
use Componenta\Stdlib\ResourceStreamReader;
use Componenta\Stdlib\ResourceStreamReadMode;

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
            $boundary = ResourceStreamReader::readRange(
                $handle,
                max(0, $size - 1),
                $size === 0 ? 1 : 2,
                ResourceStreamReadMode::Consume,
            );
            if (strlen($boundary) !== ($size === 0 ? 0 : 1)) {
                throw new ResourceStreamSeekException('Unable to verify reported stream length.');
            }
        }
        return min($size, $length);
    }
}
