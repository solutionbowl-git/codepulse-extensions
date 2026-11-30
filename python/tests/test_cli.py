import json
import os
import shutil
import tempfile
import unittest

from codepulse import cli
from codepulse.errors import ActivationRefused, CodePulseError

KEY = "cp_ext_" + "a" * 43


class FakeClient:
    def __init__(self, activation=None, scan=None, submitted=None, raises=None):
        self.activation = activation or {"project": "demo", "platform": "python",
                                         "products": ["project-estimate"], "capabilities": ["scan"],
                                         "can_scan": True}
        self.scan_result = scan or {"status": "done", "file_count": 1, "findings": []}
        self.submitted = submitted or {"scan_id": 9, "files": 1, "status": "queued"}
        self.raises = raises
        self.uploaded = None

    def activate(self):
        if self.raises:
            raise self.raises
        return self.activation

    def scan(self, files):
        self.uploaded = files
        return self.submitted

    def get_scan(self, scan_id):
        return self.scan_result

    def wait_for_scan(self, scan_id, on_tick=None, **kw):
        if on_tick:
            on_tick("done")
        return self.scan_result


class CliTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix="codepulse-cli-")
        with open(os.path.join(self.root, "app.py"), "w") as fh:
            fh.write("x = 1\n")
        self.out, self.err = [], []

    def tearDown(self):
        shutil.rmtree(self.root, ignore_errors=True)

    def run_cli(self, args, client=None, env=None):
        return cli.run(args + ["--path", self.root],
                       out=self.out.append, err=self.err.append,
                       client=client, env=env if env is not None else {"CODEPULSE_KEY": KEY})

    def stdout(self):
        return "\n".join(self.out)

    def stderr(self):
        return "\n".join(self.err)

    def test_help_and_version(self):
        self.assertEqual(0, cli.run(["--help"], out=self.out.append, err=self.err.append))
        self.assertIn("no Git credentials needed", self.stdout())
        self.out.clear()
        self.assertEqual(0, cli.run(["--version"], out=self.out.append, err=self.err.append))
        self.assertEqual(cli.VERSION, self.stdout())

    def test_no_key_flag_exists(self):
        # The usage text explains *why* there is no --key flag, so look for an option line.
        self.assertNotRegex(cli.USAGE, r"(?m)^\s+--key\s")
        code = cli.run(["--key", KEY, "scan"], out=self.out.append, err=self.err.append)
        self.assertEqual(1, code)
        self.assertIn("Unknown option --key", self.stderr())

    def test_missing_key_explains_how_to_set_one(self):
        code = self.run_cli(["scan"], env={})
        self.assertEqual(1, code)
        self.assertIn("No Code Pulse key found", self.stderr())
        self.assertIn("CODEPULSE_KEY", self.stderr())

    def test_preview_sends_nothing_and_needs_no_key(self):
        code = self.run_cli(["preview"], env={})
        self.assertEqual(0, code)
        self.assertIn("app.py", self.stdout())
        self.assertIn("Nothing was sent", self.stdout())

    def test_activate_reports_the_account(self):
        self.assertEqual(0, self.run_cli(["activate"], client=FakeClient()))
        self.assertIn("Key accepted for demo", self.stdout())
        self.assertIn("can scan:     yes", self.stdout())

    def test_activate_exits_1_when_it_cannot_scan(self):
        fake = FakeClient(activation={"project": "demo", "platform": "python", "products": [], "can_scan": False})
        self.assertEqual(1, self.run_cli(["activate"], client=fake))

    def test_refusal_exits_3_with_the_server_message(self):
        fake = FakeClient(raises=ActivationRefused("Your subscription has lapsed.", code="no_active_subscription"))
        self.assertEqual(3, self.run_cli(["activate"], client=fake))
        self.assertIn("Your subscription has lapsed.", self.stderr())

    def test_scan_uploads_and_prints_findings(self):
        fake = FakeClient(scan={"status": "done", "file_count": 1, "findings": [
            {"severity": "high", "file_path": "app.py", "title": "Broad except"}]})
        code = self.run_cli(["scan", "--no-color"], client=fake)
        self.assertEqual(0, code)
        self.assertEqual(["app.py"], [f["path"] for f in fake.uploaded])
        self.assertIn("Broad except", self.stdout())

    def test_fail_on_turns_findings_into_a_failed_build(self):
        fake = FakeClient(scan={"status": "done", "file_count": 1, "findings": [
            {"severity": "critical", "file_path": "app.py", "title": "SQL injection"}]})
        self.assertEqual(1, self.run_cli(["scan", "--fail-on", "high", "--no-color"], client=fake))

    def test_no_wait_tells_you_how_to_come_back(self):
        fake = FakeClient()
        self.assertEqual(0, self.run_cli(["scan", "--no-wait"], client=fake))
        self.assertIn("codepulse status 9", self.stdout())

    def test_json_goes_to_stdout_and_progress_to_stderr(self):
        fake = FakeClient()
        self.assertEqual(0, self.run_cli(["scan", "--json"], client=fake))
        parsed = json.loads(self.stdout())
        self.assertEqual("done", parsed["status"])

    def test_status_fetches_an_earlier_scan(self):
        fake = FakeClient(scan={"status": "done", "file_count": 2, "findings": []})
        self.assertEqual(0, self.run_cli(["status", "9", "--no-color"], client=fake))
        self.assertIn("Scan 9: done", self.stdout())

    def test_unknown_command_exits_2(self):
        self.assertEqual(2, self.run_cli(["frobnicate"], client=FakeClient()))

    def test_empty_project_is_explained(self):
        empty = tempfile.mkdtemp(prefix="codepulse-empty-")
        try:
            code = cli.run(["preview", "--path", empty], out=self.out.append, err=self.err.append, env={})
            self.assertEqual(1, code)
            self.assertIn("No source files to scan", self.stderr())
        finally:
            shutil.rmtree(empty, ignore_errors=True)

    def test_exposed_key_in_config_is_warned_about(self):
        with open(os.path.join(self.root, "codepulse.json"), "w") as fh:
            json.dump({"key": KEY}, fh)
        self.run_cli(["scan", "--no-color"], client=FakeClient(), env={})
        self.assertIn("not in .gitignore", self.stderr())


if __name__ == "__main__":
    unittest.main()
