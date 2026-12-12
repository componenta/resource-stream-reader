# Resource Stream Reader

[Русская документация](README.ru.md)

Bounded binary reading from caller-owned PHP stream resources. PHP 8.4+, no runtime dependencies.

```sh
composer require componenta/resource-stream-reader:^2.0
```

```php
use Componenta\Stdlib\ResourceStreamReader;
use Componenta\Stdlib\StreamReadMode;

$stream = fopen('php://stdin', 'rb');
foreach (ResourceStreamReader::readChunks($stream, maxBytes: 1048576, mode: StreamReadMode::Consume) as $chunk) {
    // Process binary data.
}
fclose($stream);
```

Version 2 uses the shared `Componenta\Stdlib\StreamReadMode` enum in place of `ResourceStreamReadMode`.

## API

All methods accept an open readable native PHP stream resource as the first argument and an optional mode (Auto by default).

| Method | Arguments after stream | Result |
| --- | --- | --- |
| read | ?int $maxBytes = null, StreamReadMode $mode = Auto | Complete string, limit enforced |
| readPrefix | int $maxBytes, StreamReadMode $mode = Auto | At most the requested bytes |
| readRange | int $offset, int $length, StreamReadMode $mode = Auto | Absolute range, native seek semantics |
| readTail | int $length, StreamReadMode $mode = Auto | Up to the last requested bytes, requires SEEK_END |
| readChunks | int $chunkSize = 65536, ?int $maxBytes = null, StreamReadMode $mode = Auto, bool $readAhead = false | One-shot generator of nonempty exact chunks except the last |
| readLines | ?int $maxBytes = null, ?int $maxLineBytes = null, StreamReadMode $mode = Auto | One-shot generator of LF-delimited binary lines, preserving terminators |

Auto rewinds seekable streams and restores their original position, otherwise consumes from the current position. PreservePosition requires seeking. Consume reads sequentially from the current position and leaves the cursor at its resulting position. Absolute operations always seek; Auto and PreservePosition restore the prior position.

Negative counts or a nonpositive chunk size throw InvalidArgumentException immediately. Resource validation and I/O are lazy for generators. The caller owns the resource: it is never closed, locked, or switched between blocking and nonblocking modes. Do not concurrently modify or close it during iteration. Restoration runs on exhaustion, failure or destruction; breaking while retaining a generator defers restoration.

The reader temporarily handles native warnings and notices during each PHP stream operation. It restores the caller's handler and registered error levels when the operation completes, before yielding a chunk or line. Independent streams can interleave at those yields in separate Fibers. Keep user-defined stream wrapper and filter callbacks synchronous within a stream operation, and restore any error handlers they install before returning. A Fiber switch inside such a callback exposes the temporary handler to other Fibers in the same PHP execution context.

Complete reads enforce limits on actual returned bytes, with a one-byte probe at the limit. In Consume mode the probe cannot be undone. Range and prefix do not probe past their length. Range offsets are subject to native seeking; tail requires a meaningful native end. Filtered or unusual streams may not support absolute positioning. Restoring a byte position does not promise restoration of filter state or external side effects. Tail reading checks both native positioning functions before changing the cursor. Chunk read-ahead is disabled by default; explicitly enabling it for small chunks permits a bounded 64 KiB read buffer and may advance the cursor beyond delivered chunks. Lines may read ahead within one native request. Short positive reads are processed; empty reads without EOF fail rather than spin. A blocking stream can block indefinitely; this is not an async readiness API. Memory depends on chunk size or longest line; complete reads accumulate content.

Expected I/O errors implement ResourceStreamReadExceptionInterface. ResourceStreamReadException covers resource and read failures; ResourceStreamSeekException covers positioning; ResourceStreamPositionRestoreException retains the restoration failure in getPrevious() and any earlier failure in readFailure. ResourceStreamReadSizeLimitException and ResourceStreamReadLineSizeLimitException expose maxBytes and maxLineBytes respectively. Unexpected programming errors propagate unless restoration also fails.

```sh
composer check
composer bench
```

On 32-bit PHP, a native end position may wrap to a nonnegative integer. Tail reads verify the reported boundary by reading up to two bytes before using it as an absolute offset. An unrepresentable or unverifiable end raises an expected reader exception rather than returning bytes from a false tail. Position-preserving modes require a representable original cursor; use Consume for large streams whose original position cannot be represented by PHP's integer type.
