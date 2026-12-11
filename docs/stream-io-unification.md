# Stream I/O unification — bounded read phase

Native baseline `e7e8d2886d9fbc311655c6f10531ef124bf41522`; PSR reader baseline `c45949ee1b663a337bfa6dddd4421920b72ef69b`; file reader baseline `b96dba6e070b05315bf38f662f4a7d0869673474`.

StreamReadOperations is the PHP-only owner of common bounded blocks, logical chunk coalescing/read-ahead, LF-delimited lines, byte/line budgets, collection and end verification. The transport must return a nonempty string no longer than requested or null at verified EOF. Native metadata, scoped warnings, open-resource checks, actual reads/seeks, positioning cleanup and native exception classes stay in ResourceStreamReader. PSR and file consumers use the exact same core without a PSR dependency in native readers.

No change to the read grammar, signatures, generator cleanup, ownership, limit probing or exception contracts is intended. Existing read modes are retained only during the staged migration; replacing them with one canonical mode requires coordinated consumers. Reuse the current public reader seams and existing tests; do not lower existing coverage/mutation gates. Candidate checks, native 32-bit positioning and sparse-file cases, cross-package read parity and paired performance comparison are required before acceptance.

- [ ] PSR reader delegates the bounded loop, lines and extent predicate.
- [ ] FileReader delegates the narrow-size predicate; preserve its exception contract.
- [ ] Check the actual consumer graph, consolidate mode/position lifecycle if semantics match.
- [ ] Native and PSR integration/benchmark/quality results.
- [ ] No release until all acceptance evidence is available.

## Canonical mode and cursor lifecycle

The [initial shared reader CI](https://github.com/componenta/resource-stream-reader/actions/runs/48872636383) passed all four PHP/OS jobs (46 tests / 172 assertions, PHPStan MAX, 92.7% line coverage, 275/284 mutations detected). The first exact cross-package [integration run](https://github.com/componenta/file-writer/actions/runs/48873371662) passed all four jobs, including native i386 sparse-file contracts and 59,743 independent checks per runtime.

This coordinated change replaces ResourceStreamReadMode with the single StreamReadMode enum owned by the native package, without an old type alias. The breaking native reader candidate must be resolved as 2.0.0; PSR reader's relocated enum is unchanged at its public namespace, and its coordinated candidate uses 1.2.0. The native package conflicts with older PSR readers to prevent two declarations of StreamReadMode. FileReader and integration consumers migrate to the canonical mode. Versions are candidate path metadata only, not published releases.

StreamReadOperations::positioned owns the lazy save/rewind/read/restore state machine and the primary/cleanup exception relationship. Native resource metadata, function availability, scoped warning conversion and transport-specific errors remain in the native adapter. PSR uses the same state machine with its original capability checks, rewind and raw restoration failure. Existing public contract suites remain the acceptance seam; test edits here only migrate the enum name. No thresholds are lowered. Runtime acceptance and paired performance comparison are pending.

The first canonical-mode [native CI](https://github.com/componenta/resource-stream-reader/actions/runs/48874559199) passed all 46 runtime tests (172 assertions), then failed PHPStan contextual return inference for the inline arrow callback returning a Generator. Bind the operation in a separate explicitly typed closure instead of suppressing the diagnostic or adding a generator frame. No behavior, tests or gates changed. Re-run the exact candidate before refreshing all pins.

## Cursor dispatch optimization

The complete [writer-optimized integration](https://github.com/componenta/file-writer/actions/runs/48877770892) passed all four jobs, including actual i386 and independent model checks. Reader latency remained +40.2% / +41.8% for native 64-byte Auto prefix reads and +75.4% / +74.0% for PSR prefix reads on PHP 8.4 / 8.5 with OPcache enabled. Compose the one cursor lifecycle in StreamReadLifecycle rather than allocate seven closures and an additional generator on each read. Native metadata, function capability checks, scoped diagnostics and exception identity stay in the native adapter. PSR and native continue to use one algorithm. The bounded block/line and extent operations are unchanged in this slice so the lifecycle cost can be measured separately. No public reader signature, test expectation or quality gate changes; results pending.

## Block dispatch optimization

The [cursor-optimized integration](https://github.com/componenta/file-writer/actions/runs/48878747768) passed all four PHP/OS jobs, including native i386 and the independent model (760 operations and 59,743 exact checks per runtime). With OPcache enabled, residual native 64-byte Auto prefix latency was +12.1% / +12.3% on PHP 8.4 / 8.5, compared to +40.2% / +41.8% previously; PSR prefix latency was +33.1% / +32.1%, compared to +75.4% / +74.0%. The next isolated slice composes the existing bounded block loop in StreamReadBlocks, replacing per-operation reader and limit callbacks with private adapter hooks. The logical chunk remainder is calculated once per iteration. No changes to read-ahead policy, exact byte limits, EOF validation, line processing, cursor ownership, public contracts, test expectations or gates. PSR and its narrow extent check must use the same trait. New performance and CI outcomes pending.
