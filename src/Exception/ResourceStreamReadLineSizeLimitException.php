<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

final class ResourceStreamReadLineSizeLimitException extends \RuntimeException implements ResourceStreamReadExceptionInterface
{
    public function __construct(public readonly int $maxLineBytes)
    {
        parent::__construct('Stream line exceeds the byte limit.');
    }
}
