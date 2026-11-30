import unittest

from codepulse.report import exit_code_for, format_findings, summary_line

SCAN = {
    "status": "done",
    "file_count": 12,
    "findings": [
        {"severity": "medium", "file_path": "b.py", "title": "Unused import"},
        {"severity": "critical", "file_path": "a.py", "line_start": 4, "title": "SQL built by string concat",
         "detail": "User input reaches the query.", "suggestion": "Use parameters.", "kind": "security"},
        {"severity": "high", "file_path": "c.py", "title": "Broad except"},
    ],
}


class ReportTest(unittest.TestCase):
    def test_summary_line_is_ordered_by_severity(self):
        self.assertEqual("1 critical, 1 high, 1 medium", summary_line(SCAN["findings"]))

    def test_findings_print_worst_first(self):
        text = format_findings(SCAN, colour=False)
        self.assertLess(text.index("CRITICAL"), text.index("HIGH"))
        self.assertLess(text.index("HIGH"), text.index("MEDIUM"))
        self.assertIn("a.py:4", text)
        self.assertIn("-> Use parameters.", text)
        self.assertIn("3 findings in 12 files", text)

    def test_limit_says_how_many_were_hidden(self):
        text = format_findings(SCAN, colour=False, limit=1)
        self.assertIn("and 2 more", text)

    def test_no_findings_reads_plainly(self):
        self.assertEqual("No findings in 5 files.",
                         format_findings({"status": "done", "file_count": 5, "findings": []}, colour=False))

    def test_failed_scan_says_so(self):
        text = format_findings({"status": "failed", "error": "model timeout"}, colour=False)
        self.assertIn("analysis failed", text)
        self.assertIn("model timeout", text)

    def test_colour_can_be_turned_off(self):
        self.assertNotIn("\033[", format_findings(SCAN, colour=False))
        self.assertIn("\033[", format_findings(SCAN, colour=True))

    def test_exit_codes_for_ci(self):
        self.assertEqual(0, exit_code_for(SCAN, None))
        self.assertEqual(0, exit_code_for(SCAN, "none"))
        self.assertEqual(1, exit_code_for(SCAN, "critical"))
        self.assertEqual(1, exit_code_for(SCAN, "medium"))
        low_only = {"findings": [{"severity": "low", "file_path": "x.py"}]}
        self.assertEqual(0, exit_code_for(low_only, "high"))
        self.assertEqual(1, exit_code_for(low_only, "low"))

    def test_report_never_prints_a_key(self):
        scan = {"status": "done", "file_count": 1,
                "findings": [{"severity": "low", "file_path": "x.py",
                              "title": "Key cp_ext_" + "a" * 43 + " is hardcoded"}]}
        self.assertNotIn("cp_ext_" + "a" * 43, format_findings(scan, colour=False))


if __name__ == "__main__":
    unittest.main()
