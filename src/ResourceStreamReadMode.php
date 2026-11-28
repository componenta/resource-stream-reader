<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

enum ResourceStreamReadMode
{
    /** Seekable: read from start and restore; otherwise consume. */
    case Auto;
    /** Require seeking and restore the original position. */
    case PreservePosition;
    /** Consume from the current position; absolute reads seek explicitly. */
    case Consume;
}
