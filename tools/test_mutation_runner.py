import pathlib
import tempfile
import unittest
from mutation_runner import classify


class MutationResultTest(unittest.TestCase):
    def test_requires_executed_expected_tests(self):
        with tempfile.TemporaryDirectory() as directory:
            report = pathlib.Path(directory) / "junit.xml"
            baseline = {("Fixture", "contract")}
            self.assertEqual(classify(1, report, baseline)[0], "inconclusive")
            report.write_text("<testsuites/>")
            self.assertEqual(classify(0, report, baseline)[0], "inconclusive")
            report.write_text('<testsuites><testcase classname="Fixture" name="contract"/></testsuites>')
            self.assertEqual(classify(0, report, baseline)[0], "passed")
            self.assertEqual(classify(1, report, baseline)[0], "inconclusive")
            report.write_text('<testsuites><testcase classname="Fixture" name="contract"><failure/></testcase></testsuites>')
            self.assertEqual(classify(1, report, baseline)[0], "killed")
            self.assertEqual(classify(-9, report, baseline)[0], "inconclusive")
            self.assertEqual(classify(255, report, baseline)[0], "inconclusive")
            self.assertEqual(classify(0, report, baseline)[0], "inconclusive")
            report.write_text('<testsuites><testcase classname="Fixture" name="other"><error/></testcase></testsuites>')
            self.assertEqual(classify(2, report, baseline)[0], "inconclusive")
            report.write_text('<testsuites><testcase classname="Fixture" name="contract"><skipped/></testcase></testsuites>')
            self.assertEqual(classify(0, report, baseline)[0], "inconclusive")


if __name__ == "__main__":
    unittest.main()
