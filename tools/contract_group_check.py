#!/usr/bin/env python3
"""RZ-G1: prove from a PHPUnit JUnit log that the PostgreSQL job collected and EXECUTED its tests.

The set of opt-in contract cases is the PHPUnit group `rz-g1-contract`, read from
`phpunit --list-tests-xml FILE --group rz-g1-contract` (verified on PHPUnit 11.5). It is never
derived from a test name: a case that leaves the group keeps its `testContract...` name.

  normal    every collected test is in the JUnit log exactly once; every test outside the group
            passed (no skip, failure or error); the ONLY skips are group members. This is the
            "skips here are failures" gate of the job, with the group as its one exception.
  contract  the log is the opt-in run (`--group rz-g1-contract`, RAZY_RZ_G1_CONTRACT=1): every
            member is present and executed (passed or failed, never skipped) and no non-member is
            counted. --require-green also fails on a failed member (the gate from PR 2 on).

Both modes: a test in the log that the list does not name fails, and --expect CLASS=N pins how
many tests of CLASS were collected (a class that silently stops being collected fails).

usage: contract_group_check.py --mode normal|contract --all ALL.xml --group GROUP.xml --junit LOG.xml
                            [--expect CLASS=N ...] [--expect-group N] [--require-green]
"""
from __future__ import annotations

import argparse
import re
import sys
import xml.etree.ElementTree as ET

_DATASET_NAMED = re.compile(r'^(?P<m>.+?) with data set "(?P<d>.*)"$', re.S)
_DATASET_INDEX = re.compile(r"^(?P<m>.+?) with data set #(?P<d>\d+)$")


def listed_ids(path: str) -> list[str]:
    """Test ids (`Class::method` or `Class::method#dataset`) of a --list-tests-xml file."""
    root = ET.parse(path).getroot()
    return [el.get("id", "") for el in root.iter() if el.tag.rsplit("}", 1)[-1] == "testMethod"]


def junit_results(path: str) -> list[tuple[str, str]]:
    """(id, outcome) per JUnit testcase; outcome is passed, failed, error or skipped."""
    results = []
    for case in ET.parse(path).getroot().iter("testcase"):
        name = case.get("name", "")
        match = _DATASET_NAMED.match(name) or _DATASET_INDEX.match(name)
        test_id = f"{case.get('class', '')}::" + (f"{match['m']}#{match['d']}" if match else name)
        children = {child.tag for child in case}
        outcome = ("error" if "error" in children else "failed" if "failure" in children
                   else "skipped" if "skipped" in children else "passed")
        results.append((test_id, outcome))
    return results


def check(mode: str, all_ids: list[str], group_ids: list[str], results: list[tuple[str, str]],
          expect: dict[str, int], expect_group: int | None, require_green: bool) -> list[str]:
    problems: list[str] = []
    group = set(group_ids)
    collected = set(all_ids) | group
    if not group:
        problems.append("the rz-g1-contract group lists no test (wrong group name or file)")
    if expect_group is not None and len(group) != expect_group:
        problems.append(f"rz-g1-contract group has {len(group)} cases, expected {expect_group}")
    for cls, count in expect.items():
        got = sum(1 for test_id in all_ids if test_id.split("::", 1)[0] == cls)
        if got != count:
            problems.append(f"{cls}: {got} tests collected, expected {count}")

    seen: dict[str, list[str]] = {}
    for test_id, outcome in results:
        seen.setdefault(test_id, []).append(outcome)
    for test_id, outcomes in seen.items():
        if len(outcomes) > 1:
            problems.append(f"{test_id}: reported {len(outcomes)} times")

    expected_ids = group if mode == "contract" else collected
    for test_id in sorted(set(seen) - expected_ids):
        what = "a non-member is counted in the contract run" if mode == "contract" else "not in the collected list"
        problems.append(f"{test_id}: {what}")
    for test_id in sorted(expected_ids - set(seen)):
        problems.append(f"{test_id}: collected but missing from the JUnit log (not executed)")

    for test_id in sorted(expected_ids & set(seen)):
        outcome = seen[test_id][0]
        member = test_id in group
        if mode == "contract":
            if outcome == "skipped":
                problems.append(f"{test_id}: contract member skipped (must execute)")
            elif require_green and outcome != "passed":
                problems.append(f"{test_id}: contract member {outcome}")
        elif member and outcome != "skipped":
            problems.append(f"{test_id}: contract member {outcome} in the normal suite (must skip there)")
        elif not member and outcome != "passed":
            problems.append(f"{test_id}: {outcome} (only rz-g1-contract members may skip)")
    return problems


def summary(mode: str, group_ids: list[str], results: list[tuple[str, str]]) -> str:
    group = set(group_ids)
    tally: dict[str, dict[str, int]] = {"member": {}, "other": {}}
    for test_id, outcome in results:
        bucket = tally["member" if test_id in group else "other"]
        bucket[outcome] = bucket.get(outcome, 0) + 1
    return f"rz-g1 {mode}: group members {tally['member']}; other tests {tally['other']}"


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--mode", choices=["normal", "contract"], required=True)
    ap.add_argument("--all", required=True)
    ap.add_argument("--group", required=True)
    ap.add_argument("--junit", required=True)
    ap.add_argument("--expect", action="append", default=[], metavar="CLASS=N")
    ap.add_argument("--expect-group", type=int)
    ap.add_argument("--require-green", action="store_true")
    a = ap.parse_args(argv)
    expect = {k: int(v) for k, v in (item.rsplit("=", 1) for item in a.expect)}
    group_ids = listed_ids(a.group)
    results = junit_results(a.junit)
    problems = check(a.mode, listed_ids(a.all), group_ids, results, expect, a.expect_group, a.require_green)
    print(summary(a.mode, group_ids, results))
    for problem in problems:
        print(f"::error::{problem}")
    return 1 if problems else 0


if __name__ == "__main__":
    sys.exit(main())
