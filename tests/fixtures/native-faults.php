<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fread($stream, int $length): string|false
    {
        if ($length < 1 || $length > 65536) {
            throw new \LogicException('Unexpected native read size.');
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
        if ($GLOBALS['failRestore'] && $offset === 3 && $whence === SEEK_SET) {
            return -1;
        }
        return \fseek($stream, $offset, $whence);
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
    $GLOBALS['failRestore'] = false;
    $GLOBALS['failEof'] = false;
    $stream = fopen('php://memory', 'w+b');
    $bytes = str_repeat("ab\0\xff\r\n", 15000) . 'end';
    fwrite($stream, $bytes);
    fseek($stream, 3);
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        foreach ([1, 7, 8, 8191, 8192, 8193, 65536] as $size) {
            foreach ([false, true] as $ahead) {
                verify(iterator_to_array(Reader::readChunks($stream, $size, strlen($bytes), readAhead: $ahead)) === str_split($bytes, $size), 'Short-read chunks changed.');
                verify(ftell($stream) === 3, 'Cursor not restored.');
            }
        }
        verify(Reader::read($stream) === $bytes, 'Short-read full content changed.');
        verify(Reader::readRange($stream, 13, 19) === substr($bytes, 13, 19), 'Short-read range changed.');
        verify(Reader::readTail($stream, 13) === substr($bytes, -13), 'Short-read tail changed.');
        verify(iterator_to_array(Reader::readLines($stream)) === [...array_fill(0, 15000, "ab\0\xff\r\n"), 'end'], 'Short-read lines changed.');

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
        verify(is_resource($stream), 'Caller resource closed.');
        echo "Native faults and cleanup verified.\n";
    } finally {
        restore_error_handler();
        fclose($stream);
    }
}
