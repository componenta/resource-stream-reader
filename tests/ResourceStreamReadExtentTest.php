<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\ResourceStreamSeekException;
use Componenta\Stdlib\Internal\ResourceStreamReadExtent;

it('verifies narrow native end positions before selecting tail lengths', function (string $content, int $reported, int $length, int $integerBytes, ?int $expected): void {
    $stream = fopen('php://temp', 'w+b');
    expect(is_resource($stream))->toBeTrue();
    try {
        expect(fwrite($stream, $content))->toBe(strlen($content));
        rewind($stream);
        if ($expected === null) {
            expect(fn () => ResourceStreamReadExtent::tailLength($stream, $reported, $length, $integerBytes))
                ->toThrow(ResourceStreamSeekException::class, 'Unable to verify reported stream length.');
        } else {
            expect(ResourceStreamReadExtent::tailLength($stream, $reported, $length, $integerBytes))->toBe($expected);
        }
    } finally {
        fclose($stream);
    }
})->with([
    ["a\0b", 0, 1, 4, null],
    ["a\0b", 1, 1, 4, null],
    ["a\0b", 2, 0, 4, null],
    ["a\0b", 4, 1, 4, null],
    ["a\0b", 3, 0, 4, 0],
    ["a\0b", 3, 1, 4, 1],
    ["a\0b", 3, 7, 4, 3],
    ['', 0, 2, 4, 0],
    ["a\0b", 3, 1, 8, 1],
    ["a\0b", 3, 7, 8, 3],
]);
