<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fread($stream, int $length): string|false
    {
        if ($length < 1 || $length > 65536) {
            throw new \LogicException('Unexpected native read size.');
        }
        $nested = $GLOBALS['readNested'];
        if ($nested !== null) {
            $GLOBALS['readNested'] = null;
            $nested();
        }
        return match ($GLOBALS['readFault']) {
            'over' => str_repeat('x', $length + 1),
            'stall' => '',
            'warning' => throw new \ErrorException('native read diagnostic'),
            'defect' => throw new \LogicException('native implementation defect'),
            default => \fread($stream, min($length, 7)),
        };
    }

    function fseek($stream, int $offset, int $whence = SEEK_SET): int
    {
        if ($GLOBALS['failSeek'] && $offset === 1 && $whence === SEEK_SET) {
            throw new \ErrorException('native seek diagnostic');
        }
        if ($GLOBALS['failRestore'] && $offset === 3 && $whence === SEEK_SET) {
            return -1;
        }
        return \fseek($stream, $offset, $whence);
    }

    function ftell($stream): int|false
    {
        return match ($GLOBALS['positionFault']) {
            'false' => false,
            'warning' => throw new \ErrorException('native position diagnostic'),
            default => \ftell($stream),
        };
    }

    function stream_get_meta_data($stream): array
    {
        if ($GLOBALS['failMetadata']) {
            throw new \ErrorException('native metadata diagnostic');
        }
        return \stream_get_meta_data($stream);
    }

    function feof($stream): bool
    {
        if ($GLOBALS['failEof']) {
            throw new \ErrorException('native EOF diagnostic');
        }
        return \feof($stream);
    }
}

namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    use Componenta\Stdlib\ResourceStreamReader as Reader;
    use Componenta\Stdlib\Exception\ResourceStreamReadException;
    use Componenta\Stdlib\Exception\ResourceStreamReadSizeLimitException;
    use Componenta\Stdlib\Exception\ResourceStreamSeekException;
    use Componenta\Stdlib\Exception\ResourceStreamPositionRestoreException;

    function verify(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new LogicException($message);
        }
    }

    $GLOBALS['readFault'] = null;
    $GLOBALS['readNested'] = null;
    $GLOBALS['failRestore'] = false;
    $GLOBALS['failSeek'] = false;
    $GLOBALS['positionFault'] = null;
    $GLOBALS['failMetadata'] = false;
    $GLOBALS['failEof'] = false;
    $scenario = $argv[1] ?? '';
    $repetitions = $scenario === 'failures' ? 45 : 15000;
    $stream = fopen('php://memory', 'w+b');
    $bytes = str_repeat("ab\0\xff\r\n", $repetitions) . 'end';
    fwrite($stream, $bytes);
    fseek($stream, 3);
    $handled = [];
    $handler = static function (int $severity) use (&$handled): bool {
        $handled[] = $severity;
        return true;
    };
    set_error_handler($handler, E_WARNING | E_USER_NOTICE);
    try {
        foreach ([
            ['failMetadata', true, static fn () => Reader::readPrefix($stream, 1), ResourceStreamReadException::class, 'Unable to inspect stream metadata.', 'native metadata diagnostic'],
            ['positionFault', 'false', static fn () => Reader::readPrefix($stream, 1), ResourceStreamSeekException::class, 'Unable to determine stream position.', null],
            ['positionFault', 'warning', static fn () => Reader::readPrefix($stream, 1), ResourceStreamSeekException::class, 'Unable to determine stream position.', 'native position diagnostic'],
            ['failSeek', true, static fn () => Reader::readRange($stream, 1, 1), ResourceStreamSeekException::class, 'Unable to seek stream.', 'native seek diagnostic'],
        ] as [$fault, $value, $read, $expected, $message, $diagnostic]) {
            $previous = $GLOBALS[$fault];
            $GLOBALS[$fault] = $value;
            try {
                $read();
                throw new LogicException("Expected a failure for $fault.");
            } catch (ResourceStreamReadException|ResourceStreamSeekException $error) {
                verify($error instanceof $expected && $error->getMessage() === $message, 'Wrong stream failure classification.');
                verify($error->getPrevious()?->getMessage() === $diagnostic, 'Native stream diagnostic was lost.');
            } finally {
                $GLOBALS[$fault] = $previous;
            }
            verify(is_resource($stream) && ftell($stream) === 3, 'A metadata or position failure changed caller state.');
        }
        if ($scenario === 'diagnostics') {
            echo "Native metadata and position faults verified.\n";
            return;
        }

        foreach ([1, 7, 8, 8191, 8192, 8193, 65536] as $size) {
            foreach ([false, true] as $ahead) {
                verify(iterator_to_array(Reader::readChunks($stream, $size, strlen($bytes), readAhead: $ahead)) === str_split($bytes, $size), 'Short-read chunks changed.');
                verify(ftell($stream) === 3, 'Cursor not restored.');
            }
        }
        verify(Reader::read($stream) === $bytes, 'Short-read full content changed.');
        verify(Reader::readRange($stream, 13, 19) === substr($bytes, 13, 19), 'Short-read range changed.');
        verify(Reader::readTail($stream, 13) === substr($bytes, -13), 'Short-read tail changed.');
        verify(iterator_to_array(Reader::readLines($stream)) === [...array_fill(0, $repetitions, "ab\0\xff\r\n"), 'end'], 'Short-read lines changed.');

        $nested = fopen('php://memory', 'w+b');
        try {
            fwrite($nested, 'nested');
            fseek($nested, 2);
            $GLOBALS['readNested'] = static function () use ($nested): void {
                verify(Reader::readRange($nested, 1, 3) === 'est', 'Nested range content changed.');
            };
            verify(Reader::readPrefix($stream, 4) === substr($bytes, 0, 4), 'Outer prefix content changed.');
            verify(ftell($stream) === 3 && ftell($nested) === 2, 'Nested reads moved a caller cursor.');

            foreach ([new LogicException('nested callback failure'), new ErrorException('nested read diagnostic')] as $cause) {
                $GLOBALS['readNested'] = static function () use ($nested, $cause): void {
                    $GLOBALS['readNested'] = static fn (): never => throw $cause;
                    Reader::readPrefix($nested, 1);
                };
                try {
                    Reader::readPrefix($stream, 4);
                    throw new LogicException('Expected nested read failure.');
                } catch (ResourceStreamReadException $error) {
                    verify($cause instanceof ErrorException && $error->getPrevious() === $cause, 'Nested diagnostic lost.');
                } catch (LogicException $error) {
                    verify($error === $cause, 'Nested programming exception changed.');
                }
                verify(ftell($stream) === 3 && ftell($nested) === 2, 'Nested failure moved a caller cursor.');
            }
        } finally {
            fclose($nested);
        }

        foreach (['over', 'stall', 'warning', 'defect', 'eof'] as $fault) {
            $GLOBALS['readFault'] = $fault;
            $GLOBALS['failEof'] = $fault === 'eof';
            try {
                Reader::read($stream);
                throw new LogicException('Expected native fault: ' . $fault);
            } catch (ResourceStreamReadException $error) {
                verify($fault !== 'defect', 'Programming defect was converted.');
                if ($fault === 'warning' || $fault === 'eof') {
                    verify($error->getPrevious() instanceof ErrorException, 'Native cause lost.');
                }
            } catch (LogicException $error) {
                verify($fault === 'defect' && $error->getMessage() === 'native implementation defect', 'Unexpected programming error.');
            }
            verify(ftell($stream) === 3, 'Fault did not restore position.');
        }
        $GLOBALS['readFault'] = null;
        $GLOBALS['failEof'] = false;
        $GLOBALS['failRestore'] = true;
        try {
            Reader::read($stream, 2);
            throw new LogicException('Expected combined limit/restoration failure.');
        } catch (ResourceStreamPositionRestoreException $error) {
            verify($error->readFailure instanceof ResourceStreamReadSizeLimitException, 'Read failure lost.');
            verify($error->getPrevious() instanceof ResourceStreamSeekException, 'Restoration failure lost.');
        }
        $GLOBALS['failRestore'] = false;
        fseek($stream, 3);
        $iterator = Reader::readChunks($stream, 4);
        verify($iterator->current() === substr($bytes, 0, 4), 'Unexpected first chunk.');
        $GLOBALS['failRestore'] = true;
        try {
            unset($iterator);
            throw new LogicException('Expected restoration failure on generator destruction.');
        } catch (ResourceStreamPositionRestoreException $error) {
            verify($error->readFailure === null, 'Unexpected earlier failure.');
            verify($error->getPrevious() instanceof ResourceStreamSeekException, 'Restoration cause lost.');
        }
        $previous = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        verify($previous === $handler, 'Caller error handler lost.');
        @trigger_error('Test warning outside the caller mask.', E_USER_WARNING);
        trigger_error('Test notice within the caller mask.', E_USER_NOTICE);
        verify($handled === [E_USER_NOTICE], 'Caller registration levels changed or a native diagnostic escaped.');
        verify(is_resource($stream), 'Caller resource closed.');
        echo "Native faults and cleanup verified.\n";
    } finally {
        restore_error_handler();
        fclose($stream);
    }
}
