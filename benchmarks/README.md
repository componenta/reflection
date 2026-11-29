# Public API benchmarks

Install the production dependencies in two independent checkouts. From the
candidate checkout, run:

    php benchmarks/compare.php /path/to/baseline .

Each candidate and baseline process loads its own Composer autoloader. The
script alternates process order, takes five samples of 100,000 operations per
case, and reports median nanoseconds per operation. Optional arguments after
the candidate path select the odd sample count and iteration count.

Warm cases include the public callable, reflection, object, class, type
inspection/coercion and metadata APIs. Cold-reset cases include the cost of
clearing caches. The benchmark reports observations, not timing-dependent
test assertions. Run under the same PHP binary and settings on a quiet host.

The optional GitHub Actions benchmark workflow accepts a baseline ref and
runs the comparison on PHP 8.4 and 8.5. Its push trigger is restricted to
changes to the benchmark itself; ordinary library changes do not incur
benchmark runtime.

## Unified primitives and cache memory

    php benchmarks/di-primitives.php /path/to/di-checkout
    php benchmarks/cache-memory.php .
    php benchmarks/cache-memory.php /path/to/baseline

The DI comparison uses the actual source files at the pinned DI baseline
commit e203077d12048936f078d37d1cf3badd661e1716, loaded without container
initialization or installing DI. PHP 8.4 measures only those compatible
native primitives; the full DI package requires PHP 8.5.13 or later.

The paired comparison checks equivalent outputs before timing. The DI
inspection path includes its actual array snapshot and native validation;
the fresh-reflection path also includes magic-closure detection. The raw
boolean probe has weaker guarantees than the public inspector (which
detaches referenced slots); comparisons of derived reflectors also include
the stronger native-declaration guarantees of the unified implementation.
Results do not measure complete DI resolution or execution.

The memory benchmark preloads 4096 real declarations and aliases before
measurement, excludes the symbol table allocation, measures live bytes and
cache entry counts, and reports the residual after clearReflectors().
The miss scenarios distinguish unbounded symbol lookups from the bounded
metadata-miss cache. Reported residual bytes include measurement bookkeeping
and allocator effects, not automatically a leak. The benchmark generates
only its own fixed, numbered declarations; it does not evaluate user input.

The memory run also reports the number of cached metadata queries and repeats
missing-class lookup without registered autoloaders, isolating the negative
lookup cache of Composer from this library's own caches.

The callable benchmark distinguishes raw DI predicates/capture (which do not
own the array slots) from DI with its actual detachment step. Strict-mode
inspection has additional rejection guarantees. These rows must not be
interpreted as equivalent cost when the baseline lacks those guarantees.

Ordered, reversed-key and referenced pairs are measured separately so an
optimization for the common array representation does not hide regressions
for other valid representations. Closure capture is compared against the
identity operation, since an existing Closure needs no further capture.

## Complex types and same-contract comparison

    php benchmarks/compare.php /path/to/baseline . 5 100000 type-api
    php benchmarks/compare.php /path/to/previous-unified . 5 100000 unified-api

The type suite checks named, nullable, union, intersection, DNF and
relative types, including successful, impossible and ambiguous coercions.
It checks each expected result before measurement. The unified API suite
compares the same public operations and guarantees with the pinned
previous unified revision, d437b94194666a8e1cd65932e14fae4ec169cda9.
It complements, rather than replaces, the DI primitive comparison.

The comparison rejects missing cases, reordered cases, and non-positive or
non-finite timing samples instead of silently comparing inconsistent runs.


## Structural caches

    php benchmarks/compare.php /path/to/previous-unified . 5 5000 structural-api
    php benchmarks/structural-memory.php /path/to/previous-unified
    php benchmarks/structural-memory.php .

The structural suite separates reused and newly reflected native types,
small and large class declarations, short lookups, full traversal,
borrowed reflectors and cold calls with cache reset. All timed paths
assert their expected result before measurement. The large fixture has
96 methods, 96 properties and 97 constants, with sparse annotations.
Memory is measured with live type keys retained and again after clearing
the caches. No attribute instances or lookup values are retained by the
structural caches; the memory script verifies release of their weak keys.

A general weak cache of composite member reflectors was evaluated and rejected:
its cold-path cost and retained native member graph outweighed the measured
warm-path improvement. The structural suite remains to detect regressions.

Distinct negative queries are measured separately from repeated misses. The
adaptive index promotes after its bounded short-query miss cache is full;
memory is then bounded by declarations rather than distinct query names.

The type contract comparison runs the same deterministic matrix against the
pre-conversion-optimization commit 2e1b05e3292572a3ed70e8f99e495329ec0fa6d2
and the candidate. It compares values (including exact float bits), exception
classes/messages and diagnostics for native named, nullable, union, intersection
and DNF types, numeric limits, callable routes, iterables and relative scopes.
The comparison is deliberately separate from timing and uses independent
processes and freshly created values for each observation.
