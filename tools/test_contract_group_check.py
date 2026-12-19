"""RZ-G1: contract_group_check.py keys on the rz-g1-contract GROUP and the ACTUAL JUnit outcome.
Run: python3 -m unittest discover -s tools -p 'test_contract_group_check.py'
"""
from __future__ import annotations

import importlib.util
import io
import sys
import tempfile
import unittest
from contextlib import redirect_stdout
from pathlib import Path
from xml.sax.saxutils import quoteattr

SCRIPT = Path(__file__).resolve().parent / "contract_group_check.py"
SPEC = importlib.util.spec_from_file_location("contract_group_check_copy", SCRIPT)
chk = importlib.util.module_from_spec(SPEC)
sys.modules["contract_group_check_copy"] = chk
SPEC.loader.exec_module(chk)

CLS = "Razy\\Tests\\MigrationAtomicityTest"
MOVED = f"{CLS}::testContractStatusNeverModifiesTheDatabase"  # keeps its prefix, left the group
MEMBER = f"{CLS}::testContractAFailingSecondStatement"
DATASET = f"{CLS}::testContractRefuses#a custom alias"
PLAIN_MEMBER = f"{CLS}::someCaseWithoutThePrefix"  # a member whose name says nothing
PREPARED = f"{CLS}::testMechanismAPreparedTransaction"
GROUP = [MEMBER, DATASET, PLAIN_MEMBER]
ALL = [PREPARED, MOVED, *GROUP]


def list_xml(ids: list[str]) -> str:
    body = "".join(f"<testMethod id={quoteattr(i)} name={quoteattr(i.split('::')[1].split('#')[0])}/>" for i in ids)
    return f'<?xml version="1.0"?><testSuite xmlns="https://xml.phpunit.de/testSuite"><tests><testClass>{body}</testClass></tests></testSuite>'


def junit_xml(outcomes: dict[str, str] | list[tuple[str, str]], indexed: bool = False) -> str:
    """JUnit log; `indexed` writes a numeric data set the way PHPUnit names an unnamed one (`with data set #0`)."""
    cases = []
    for test_id, outcome in (outcomes.items() if isinstance(outcomes, dict) else outcomes):
        cls, rest = test_id.split("::", 1)
        method, _, data = rest.partition("#")
        name = (f"{method} with data set #{data}" if indexed and data.isdigit()
                else f'{method} with data set "{data}"' if data else method)
        child = {"passed": "", "skipped": "<skipped/>", "failed": "<failure>x</failure>", "error": "<error>x</error>"}[outcome]
        cases.append(f"<testcase name={quoteattr(name)} class={quoteattr(cls)}>{child}</testcase>")
    return f'<?xml version="1.0"?><testsuites><testsuite>{"".join(cases)}</testsuite></testsuites>'


def normal_ok() -> dict[str, str]:
    return {PREPARED: "passed", MOVED: "passed", MEMBER: "skipped", DATASET: "skipped", PLAIN_MEMBER: "skipped"}


class CheckTest(unittest.TestCase):
    def run_check(self, mode: str, outcomes: dict[str, str] | list[tuple[str, str]], *extra: str, group: list[str] = GROUP,
                  all_ids: list[str] = ALL, indexed: bool = False) -> tuple[int, str]:
        with tempfile.TemporaryDirectory() as tmp:
            paths = {}
            for key, text in (("all", list_xml(all_ids)), ("group", list_xml(group)), ("junit", junit_xml(outcomes, indexed))):
                paths[key] = Path(tmp, f"{key}.xml")
                paths[key].write_text(text, encoding="utf-8")
            out = io.StringIO()
            with redirect_stdout(out):
                code = chk.main(["--mode", mode, "--all", str(paths["all"]), "--group", str(paths["group"]),
                                 "--junit", str(paths["junit"]), *extra])
        return code, out.getvalue()

    # normal suite

    def test_normal_run_with_only_members_skipped_passes(self):
        code, out = self.run_check("normal", normal_ok(), "--expect", f"{CLS}=5", "--expect-group", "3")
        self.assertEqual(0, code, out)

    def test_moved_case_keyed_on_group_not_name(self):
        # mutant "check keys on the testContract name": the moved case would be treated as a member and the
        # unprefixed member as an ordinary test; both of these runs would then flip.
        self.assertEqual(0, self.run_check("normal", normal_ok())[0])
        skipped_moved = normal_ok() | {MOVED: "skipped"}
        code, out = self.run_check("normal", skipped_moved)
        self.assertEqual(1, code)
        self.assertIn("only rz-g1-contract members may skip", out)

    def test_a_skipped_non_member_fails_normal(self):
        # e.g. the prepared-transaction test when max_prepared_transactions is 0
        code, out = self.run_check("normal", normal_ok() | {PREPARED: "skipped"})
        self.assertEqual(1, code)
        self.assertIn(PREPARED, out)

    def test_a_failed_non_member_fails_normal(self):
        self.assertEqual(1, self.run_check("normal", normal_ok() | {MOVED: "failed"})[0])

    def test_a_member_executing_in_the_normal_suite_fails(self):
        self.assertEqual(1, self.run_check("normal", normal_ok() | {MEMBER: "passed"})[0])

    def test_a_collected_test_missing_from_junit_fails(self):
        outcomes = normal_ok()
        del outcomes[PREPARED]
        code, out = self.run_check("normal", outcomes)
        self.assertEqual(1, code)
        self.assertIn("missing from the JUnit log", out)

    def test_an_uncollected_extra_test_fails(self):
        code, out = self.run_check("normal", normal_ok() | {f"{CLS}::testSurprise": "passed"})
        self.assertEqual(1, code)
        self.assertIn("not in the collected list", out)

    def test_collection_count_is_pinned(self):
        self.assertEqual(1, self.run_check("normal", normal_ok(), "--expect", f"{CLS}=56")[0])
        self.assertEqual(1, self.run_check("normal", normal_ok(), "--expect-group", "36")[0])

    def test_an_empty_group_fails(self):
        outcomes = {PREPARED: "passed", MOVED: "passed"}
        self.assertEqual(1, self.run_check("normal", outcomes, group=[])[0])

    def test_an_empty_group_fails_on_its_own(self):
        # The all-list lacks the members too, so nothing else is wrong: only the empty-group rule can fail this run.
        code, out = self.run_check("normal", {PREPARED: "passed", MOVED: "passed"}, group=[], all_ids=[PREPARED, MOVED])
        self.assertEqual(1, code)
        self.assertEqual(["::error::the rz-g1-contract group lists no test (wrong group name or file)"],
                         [line for line in out.splitlines() if line.startswith("::error::")])

    def test_a_testcase_reported_twice_fails(self):
        cases = list(normal_ok().items()) + [(PREPARED, "passed")]
        code, out = self.run_check("normal", cases)
        self.assertEqual(1, code)
        self.assertIn(f"{PREPARED}: reported 2 times", out)

    def test_an_error_is_counted_and_fails(self):
        code, out = self.run_check("normal", normal_ok() | {PREPARED: "error"})
        self.assertEqual(1, code)
        self.assertIn(f"{PREPARED}: error (only rz-g1-contract members may skip)", out)
        self.assertIn("'error': 1", out)
        code, out = self.run_check("contract", {MEMBER: "error", DATASET: "passed", PLAIN_MEMBER: "passed"}, "--require-green")
        self.assertEqual(1, code)
        self.assertIn("contract member error", out)

    def test_an_indexed_data_set_maps_to_its_list_id(self):
        numbered = f"{CLS}::testContractNumbered#0"
        code, out = self.run_check("contract", {m: "failed" for m in [*GROUP, numbered]}, group=[*GROUP, numbered],
                                   all_ids=[*ALL, numbered], indexed=True)
        self.assertEqual(0, code, out)
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp, "j.xml")
            path.write_text(junit_xml({numbered: "skipped"}, indexed=True), encoding="utf-8")
            self.assertIn("with data set #0", path.read_text(encoding="utf-8"))
            self.assertEqual([(numbered, "skipped")], chk.junit_results(str(path)))

    # opt-in contract run

    def contract_red(self) -> dict[str, str]:
        return {MEMBER: "failed", DATASET: "failed", PLAIN_MEMBER: "failed"}

    def test_contract_run_red_by_design_passes_the_execution_check(self):
        code, out = self.run_check("contract", self.contract_red(), "--expect-group", "3")
        self.assertEqual(0, code, out)
        self.assertIn("'failed': 3", out)

    def test_contract_member_skipped_fails(self):
        # mutant "the check passes when the group is skipped"
        code, out = self.run_check("contract", self.contract_red() | {DATASET: "skipped"})
        self.assertEqual(1, code)
        self.assertIn("contract member skipped", out)

    def test_contract_whole_group_skipped_fails(self):
        self.assertEqual(1, self.run_check("contract", {m: "skipped" for m in GROUP})[0])

    def test_contract_member_missing_fails(self):
        outcomes = self.contract_red()
        del outcomes[PLAIN_MEMBER]
        code, out = self.run_check("contract", outcomes)
        self.assertEqual(1, code)
        self.assertIn("missing from the JUnit log", out)

    def test_contract_non_member_counted_fails(self):
        code, out = self.run_check("contract", self.contract_red() | {MOVED: "passed"})
        self.assertEqual(1, code)
        self.assertIn("non-member is counted", out)

    def test_contract_require_green(self):
        self.assertEqual(1, self.run_check("contract", self.contract_red(), "--require-green")[0])
        self.assertEqual(0, self.run_check("contract", {m: "passed" for m in GROUP}, "--require-green")[0])

    def test_dataset_names_map_to_list_ids(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp, "j.xml")
            path.write_text(junit_xml({DATASET: "passed", f"{CLS}::numbered#0": "skipped"}), encoding="utf-8")
            self.assertEqual([(DATASET, "passed"), (f"{CLS}::numbered#0", "skipped")], chk.junit_results(str(path)))


if __name__ == "__main__":
    unittest.main()
