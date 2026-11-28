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
        if (Reader::readPrefix($stream, 1, Mode::Consume) !== 'd') {
            throw new LogicException('Unexpected original prefix.');
        }
        try {
            Reader::readTail($stream, 1, Mode::Consume);
            throw new LogicException('Expected unavailable tail positioning capability.');
        } catch (\Componenta\Stdlib\Exception\ResourceStreamSeekException $error) {
            if (!str_contains($error->getMessage(), 'unavailable')) {
                throw new LogicException('Unexpected tail failure.', previous: $error);
            }
        }
        if (Reader::read($stream, mode: Mode::Consume) !== 'ata') {
            throw new LogicException('Tail moved the cursor before checking required capabilities.');
        }
        rewind($stream);
        if ($argv[1] === 'ftell') {
            if (Reader::readRange($stream, 1, 2, Mode::Consume) !== 'at') {
                throw new LogicException('Consume range unnecessarily requires ftell.');
            }
            rewind($stream);
        }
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
