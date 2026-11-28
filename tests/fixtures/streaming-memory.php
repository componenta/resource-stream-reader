<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Componenta\Stdlib\ResourceStreamReader as Reader;

$stream = tmpfile();
$block = str_repeat(str_repeat('x', 1023) . "\n", 64);
$size = 32 * 1024 * 1024;
try {
    for ($remaining = $size; $remaining > 0; $remaining -= strlen($block)) {
        if (fwrite($stream, $block) !== strlen($block)) {
            throw new RuntimeException('Unable to prepare stream fixture.');
        }
    }
    foreach (['readChunks', 'readLines'] as $method) {
        $total = 0;
        $position = ftell($stream);
        foreach (Reader::$method($stream, maxBytes: $size) as $item) {
            $total += strlen($item);
        }
        if ($total !== $size || ftell($stream) !== $position) {
            throw new LogicException('Streaming content or restored cursor incorrect.');
        }
    }
    echo "Bounded memory verified.\n";
} finally {
    fclose($stream);
}
