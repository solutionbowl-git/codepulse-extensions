import json
import os
import shutil
import tempfile
import unittest

from codepulse.config import load_config, require_key
from codepulse.errors import CodePulseError

GOOD_KEY = "cp_ext_" + "a" * 43


class ConfigTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix="codepulse-cfg-")

    def tearDown(self):
        shutil.rmtree(self.root, ignore_errors=True)

    def write(self, name, text):
        with open(os.path.join(self.root, name), "w", encoding="utf-8") as fh:
            fh.write(text)

    def test_env_wins_over_file(self):
        self.write("codepulse.json", json.dumps({"key": "cp_ext_from_file"}))
        cfg = load_config(flags={"path": self.root}, env={"CODEPULSE_KEY": GOOD_KEY})
        self.assertEqual(GOOD_KEY, cfg.key)
        self.assertFalse(cfg.key_from_file)

    def test_key_in_unignored_config_is_flagged(self):
        self.write("codepulse.json", json.dumps({"key": GOOD_KEY}))
        cfg = load_config(flags={"path": self.root}, env={})
        self.assertTrue(cfg.key_from_file)
        self.assertTrue(cfg.key_is_exposed)

    def test_key_in_gitignored_config_is_not_flagged(self):
        self.write("codepulse.json", json.dumps({"key": GOOD_KEY}))
        self.write(".gitignore", "codepulse.json\n")
        cfg = load_config(flags={"path": self.root}, env={})
        self.assertFalse(cfg.key_is_exposed)

    def test_project_name_from_pyproject(self):
        self.write("pyproject.toml", '[project]\nname = "acme-store"\nversion = "1.0"\n')
        cfg = load_config(flags={"path": self.root}, env={})
        self.assertEqual("acme-store", cfg.project)

    def test_project_name_falls_back_to_directory(self):
        cfg = load_config(flags={"path": self.root}, env={})
        self.assertEqual(os.path.basename(self.root), cfg.project)

    def test_exclude_merges_file_and_flags(self):
        self.write("codepulse.json", json.dumps({"exclude": ["docs/"]}))
        cfg = load_config(flags={"path": self.root, "exclude": ["tmp/"]}, env={})
        self.assertEqual(["docs/", "tmp/"], cfg.exclude)

    def test_base_url_trailing_slash_is_trimmed(self):
        cfg = load_config(flags={"path": self.root, "url": "https://x.test/"}, env={})
        self.assertEqual("https://x.test", cfg.base_url)

    def test_bad_json_is_reported_clearly(self):
        self.write("codepulse.json", "{ not json")
        with self.assertRaises(CodePulseError) as ctx:
            load_config(flags={"path": self.root}, env={})
        self.assertEqual("bad_config", ctx.exception.code)

    def test_require_key_rejects_missing_and_malformed(self):
        cfg = load_config(flags={"path": self.root}, env={})
        with self.assertRaises(CodePulseError) as ctx:
            require_key(cfg)
        self.assertEqual("no_key", ctx.exception.code)

        cfg = load_config(flags={"path": self.root}, env={"CODEPULSE_KEY": "nope"})
        with self.assertRaises(CodePulseError) as ctx:
            require_key(cfg)
        self.assertEqual("bad_key_shape", ctx.exception.code)

    def test_require_key_accepts_a_real_shape(self):
        cfg = load_config(flags={"path": self.root}, env={"CODEPULSE_KEY": GOOD_KEY})
        self.assertEqual(GOOD_KEY, require_key(cfg))


if __name__ == "__main__":
    unittest.main()
