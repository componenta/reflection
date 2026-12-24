"""Run Pest's default AST mutations against complete suites in isolated copies.

A timeout, process crash, missing report or empty suite is never a killed mutant.
The score includes all generated mutants, including uncovered and inconclusive ones.
"""
import argparse
import collections
import concurrent.futures
import json
import pathlib
import shutil
import subprocess
import tempfile
import xml.etree.ElementTree as ET

ROOT = pathlib.Path(__file__).resolve().parents[1]
SEED = "101"


def classify(returncode, report, baseline):
    try:
        cases = list(ET.parse(report).getroot().iter("testcase"))
    except (OSError, ET.ParseError):
        return "inconclusive", set()
    keys = {(case.get("classname"), case.get("name")) for case in cases}
    if not cases or len(keys) != len(cases):
        return "inconclusive", keys
    if baseline is not None and not keys <= baseline:
        return "inconclusive", keys
    failures = any(case.find("failure") is not None or case.find("error") is not None for case in cases)
    skipped = any(case.find("skipped") is not None for case in cases)
    if returncode in (1, 2) and failures and baseline is not None:
        return "killed", keys
    if returncode == 0 and not failures and not skipped and (baseline is None or keys == baseline):
        return "passed", keys
    return "inconclusive", keys


def run_suite(workspace, baseline=None):
    report = workspace / "mutation-junit.xml"
    report.unlink(missing_ok=True)
    command = [
        # A non-terminating mutant must not consume the runner's entire memory.
        "php", "-d", "opcache.enable_cli=0", "-d", "memory_limit=256M", "vendor/bin/pest",
        "--colors=never", "--do-not-cache-result", "--order-by=random",
        "--random-order-seed=" + SEED, "--log-junit=" + str(report),
    ]
    try:
        result = subprocess.run(command, cwd=workspace, capture_output=True, text=True,
                                errors="replace", timeout=90)
    except subprocess.TimeoutExpired:
        return "timeout", set(), "Suite exceeded 90 seconds"
    state, keys = classify(result.returncode, report, baseline)
    return state, keys, (result.stdout + result.stderr)[-3000:]


def isolated_copy(destination):
    shutil.copytree(ROOT, destination, ignore=shutil.ignore_patterns(
        ".git", ".phpunit.cache", ".phpstan.cache", ".temp", "coverage.xml",
        "mutation-report.json", "mutation-junit.xml", "__pycache__",
    ))


def changed_suite(workspace, item, baseline):
    source = workspace / item["path"]
    original = source.read_bytes()
    try:
        source.write_bytes(pathlib.Path(item["source"]).read_bytes())
        lint = subprocess.run(["php", "-l", str(source)], cwd=workspace,
                              capture_output=True, text=True, errors="replace", timeout=15)
        if lint.returncode != 0:
            return "invalid", lint.stdout + lint.stderr
        state, _, diagnostics = run_suite(workspace, baseline)
        return ("escaped" if state == "passed" else state), diagnostics
    finally:
        source.write_bytes(original)


def run_worker(workspace, mutants, controls, baseline):
    isolated_copy(workspace)
    state, keys, log = run_suite(workspace, baseline)
    if state != "passed" or keys != baseline:
        raise RuntimeError("Worker baseline is not green:\n" + log)
    for control in controls:
        state, diagnostics = changed_suite(workspace, control, baseline)
        if state != "escaped":
            raise RuntimeError("Unmodified AST reprint changed the suite: "
                               + control["path"] + "\n" + diagnostics)
    results = []
    for item in mutants:
        try:
            state, diagnostics = changed_suite(workspace, item, baseline)
        except subprocess.TimeoutExpired:
            state, diagnostics = "timeout", "Lint exceeded 15 seconds"
        row = {k: v for k, v in item.items() if k != "source"}
        row["status"] = state
        if state not in ("killed", "escaped"):
            row["diagnostics"] = diagnostics
        results.append(row)
        if len(results) % 25 == 0:
            print(f"{workspace.name}: {len(results)}/{len(mutants)} mutations", flush=True)
    return results


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("--min", type=float, default=80)
    cli.add_argument("--workers", type=int, default=4)
    args = cli.parse_args()
    if not 0 <= args.min <= 100 or not 1 <= args.workers <= 8:
        cli.error("Require min in [0,100] and workers in [1,8]")
    output = ROOT / "mutation-report.json"
    output.unlink(missing_ok=True)
    with tempfile.TemporaryDirectory(prefix="reflection-mutation-") as temporary:
        temp = pathlib.Path(temporary)
        manifest_dir = temp / "manifest"
        manifest_dir.mkdir()
        subprocess.run(["php", "tools/generate_mutations.php", str(manifest_dir)],
                       cwd=ROOT, check=True, timeout=600)
        manifest = json.loads((manifest_dir / "manifest.json").read_text())
        mutants = manifest["mutants"]
        controls = manifest["controls"]
        if not mutants:
            raise RuntimeError("Empty mutation set")
        clean = temp / "baseline"
        isolated_copy(clean)
        state, baseline, diagnostics = run_suite(clean)
        if state != "passed":
            raise RuntimeError("Unmodified baseline is not green:\n" + diagnostics)
        print(f"Baseline: {len(baseline)} test cases", flush=True)
        results = []
        with concurrent.futures.ThreadPoolExecutor(max_workers=args.workers) as pool:
            futures = [
                pool.submit(run_worker, temp / f"worker-{index}",
                            mutants[index::args.workers],
                            controls[index::args.workers], baseline)
                for index in range(args.workers)
            ]
            for task in concurrent.futures.as_completed(futures):
                results.extend(task.result())
                print(f"Completed {len(results)}/{len(mutants)} mutants", flush=True)
        counts = collections.Counter(row["status"] for row in results)
        score = 100 * counts["killed"] / len(mutants)
        report = {
            "baseline_tests": len(baseline), "seed": int(SEED),
            "mutator_set": "Pest DefaultSet", "total": len(mutants),
            "counts": dict(counts), "score": score, "minimum": args.min,
            "mutants": sorted(results, key=lambda row: (row["path"], row["line"], row["id"])),
        }
        output.write_text(json.dumps(report, indent=2) + "\n")
        print(json.dumps({k: v for k, v in report.items() if k != "mutants"}, indent=2))
        return 0 if score >= args.min else 1


if __name__ == "__main__":
    raise SystemExit(main())
