# Test quality

Run the usual suite using `composer check`. Reproduce independence from test order with
`composer test-order` (seeds 17, 101 and 2026). With PCOV or Xdebug enabled,
`composer test-coverage` requires at least 80% line coverage.

Run `python3 tools/mutation_runner.py --min=80 --workers=4` after installing
development dependencies. The runner uses the installed Pest mutation plugin's
default AST generator, then executes the complete Pest suite on each changed
source in an isolated copy of the package. It does not use Pest's filtered
mutation workers, since Composer eagerly loads the native callable functions
and worker failures must not be mistaken for test failures.

Every worker must first pass the unmodified suite. Each source's unmutated
AST reprint must also pass. A killed mutant requires a normal failure exit
status and an actual failing test case from the baseline JUnit report. An
empty or missing report, signal, timeout, invalid PHP or unexpected test name
does not count as killed. All generated mutants remain in the denominator.
The independent score is therefore conservative; it is not numerically
interchangeable with Pest's stock score. The JSON report lists every mutant,
including invalid and inconclusive cases, and its source diff.

The original sources are never modified. The full mutation run is slower than
filtered Pest mutation testing. No cached outcome is reused. The 80% threshold
is a quality target, not a claimed achieved score. Keep all generated mutants
in scope; investigate survivors before adding exclusions.
