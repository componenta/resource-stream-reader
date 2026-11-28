<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

final class ResourceStreamPositionRestoreException extends ResourceStreamReadException
{
    public function __construct(\Throwable $restoreFailure, public readonly ?\Throwable $readFailure = null)
    {
        parent::__construct('Unable to restore the original stream position.', previous: $restoreFailure);
    }
}
