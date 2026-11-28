<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Componenta\Stdlib\ResourceStreamReader as Reader;
use Componenta\Stdlib\ResourceStreamReadMode as Mode;
use Componenta\Stdlib\Exception\ResourceStreamReadException;

$stream = fopen('php://memory', 'w+b');
fwrite($stream, 'data');
rewind($stream);
try {
    if (in_array($argv[1], ['fseek', 'ftell'], true)) {
        if (Reader::read($stream, mode: Mode::Consume) !== 'data') {
            throw new LogicException('Consume requires unused positioning capabilities.');
        }
    }
    try {
        Reader::read($stream);
        throw new LogicException('Expected missing native capability failure.');
    } catch (ResourceStreamReadException $error) {
        if (!str_contains($error->getMessage(), 'unavailable')) {
            throw new LogicException('Unexpected capability failure.', previous: $error);
        }
    }
    echo "Unavailable read capability classified.\n";
} finally {
    fclose($stream);
}
