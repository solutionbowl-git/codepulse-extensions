import unittest

from codepulse.ignore import IgnoreRules, deny_reason, looks_like_text


class DenyTest(unittest.TestCase):
    def test_env_files_are_denied(self):
        for name in [".env", ".env.local", ".env.production", ".env.example"]:
            self.assertTrue(deny_reason(name), name)

    def test_keys_and_certs_are_denied(self):
        for name in ["server.pem", "app.key", "cert.p12", "id_rsa", "service-account-prod.json"]:
            self.assertTrue(deny_reason(name), name)

    def test_python_credential_conventions_are_denied(self):
        self.assertTrue(deny_reason("myapp/local_settings.py"))
        self.assertTrue(deny_reason("myapp/settings_local.py"))

    def test_dependency_dirs_are_denied(self):
        self.assertTrue(deny_reason(".venv/lib/python3.11/site-packages/x.py"))
        self.assertTrue(deny_reason("node_modules/left-pad/index.js"))
        self.assertTrue(deny_reason("app/__pycache__/views.cpython-311.pyc"))

    def test_lockfiles_are_denied(self):
        for name in ["poetry.lock", "Pipfile.lock", "uv.lock", "package-lock.json"]:
            self.assertTrue(deny_reason(name), name)

    def test_real_source_is_allowed(self):
        for name in ["app/views.py", "app/migrations/0001_initial.py", "manage.py", "pyproject.toml"]:
            self.assertIsNone(deny_reason(name), name)

    def test_text_detection(self):
        self.assertTrue(looks_like_text("app/views.py"))
        self.assertTrue(looks_like_text("Dockerfile"))
        self.assertTrue(looks_like_text("requirements.txt"))
        self.assertFalse(looks_like_text("logo.png"))
        self.assertFalse(looks_like_text("app.zip"))


class IgnoreRulesTest(unittest.TestCase):
    def test_simple_and_anchored(self):
        rules = IgnoreRules(["build/", "/only-root.txt", "*.log"])
        self.assertTrue(rules.ignores("build/out.js"))
        self.assertTrue(rules.ignores("only-root.txt"))
        self.assertFalse(rules.ignores("nested/only-root.txt"))
        self.assertTrue(rules.ignores("deep/dir/debug.log"))

    def test_negation(self):
        rules = IgnoreRules(["*.log", "!keep.log"])
        self.assertTrue(rules.ignores("a.log"))
        self.assertFalse(rules.ignores("keep.log"))

    def test_globstar(self):
        rules = IgnoreRules(["docs/**/draft.md"])
        self.assertTrue(rules.ignores("docs/a/b/draft.md"))

    def test_comments_and_blanks(self):
        rules = IgnoreRules(["# a comment", "", "   ", "x.py"])
        self.assertTrue(rules.ignores("x.py"))
        self.assertFalse(rules.ignores("y.py"))


if __name__ == "__main__":
    unittest.main()
