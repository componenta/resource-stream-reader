<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

/**
 * Selects the starting position and restoration policy for stream reads.
 * Range and tail reads determine their starting offset in every mode.
 */
enum StreamReadMode
{
    /** Rewind and restore a seekable stream. Read forward on other streams. */
    case Auto;
    /** Require a seekable stream. Rewind for sequential reads and restore the original position. */
    case PreservePosition;
    /** Read from the current position for sequential reads and leave the cursor after the read. */
    case Consume;
}
