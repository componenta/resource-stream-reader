<?php

declare(strict_types=1);

function runNativeReaderFixture(array $arguments): string
{
    $process = proc_open([PHP_BINARY, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect(is_resource($process))->toBeTrue();
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, (string) $errors);
    return (string) $output;
}

it('handles short native reads, invalid progress and restoration failures without leaking handlers', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    // The fixture supplies namespaced stand-ins for native functions.
    expect(runNativeReaderFixture(['-d', 'opcache.enable_cli=0', __DIR__ . '/fixtures/native-faults.php']))
        ->toContain('Native faults and cleanup verified.');
});

it('preserves metadata and position diagnostics while leaving the borrowed cursor alone', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    expect(runNativeReaderFixture([__DIR__ . '/fixtures/native-faults.php', 'diagnostics']))
        ->toContain('Native metadata and position faults verified.');
});

it('classifies missing native functions and only requires positioning when used', function (string $function): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    expect(runNativeReaderFixture(['-d', 'disable_functions=' . $function, __DIR__ . '/fixtures/unavailable-native.php', $function]))
        ->toContain('Unavailable read capability classified.');
})->with(['fread', 'feof', 'stream_get_meta_data', 'fseek', 'ftell']);

it('streams more data than the PHP memory limit with chunks and lines', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    expect(runNativeReaderFixture(['-d', 'memory_limit=16M', __DIR__ . '/fixtures/streaming-memory.php']))
        ->toContain('Bounded memory verified.');
});
