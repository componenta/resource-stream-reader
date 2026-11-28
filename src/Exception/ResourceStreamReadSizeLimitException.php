<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

final class ResourceStreamReadSizeLimitException extends \RuntimeException implements ResourceStreamReadExceptionInterface
{
    public function __construct(public readonly int $maxBytes)
    {
        parent::__construct('Stream exceeds the byte limit.');
    }
}
