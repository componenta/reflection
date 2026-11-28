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
